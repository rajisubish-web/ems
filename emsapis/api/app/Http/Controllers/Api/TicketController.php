<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Jobs\SendTicketWebhook;
use App\Mail\TicketAssignedMail;
use App\Mail\TicketReplyMail;
use App\Models\Ticket;
use App\Models\TicketActivity;
use App\Models\TicketAttachment;
use App\Models\TicketComment;
use App\Models\Milestone;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class TicketController extends Controller
{
    private const STATUSES = [
        'New', 'Accepted', 'Test', 'OnHold',
        'Ready for Rollout', 'Waiting Information', 'Invalid', 'Fixed',
        'To be Discussed',
    ];

    private const PRIORITIES = ['Highest', 'High', 'Normal', 'Low', 'Lowest'];

    private const DEPT_ADMIN_TYPE_ID = 4;
    private const EMPLOYEE_TYPE_ID = 5;

    // roles allowed to edit/delete content they didn't create themselves
    // (also required to delete a whole ticket)
    private const PRIVILEGED_TYPE_IDS = [1, 2, 3]; // Super/Company/Branch Admin

    // Allowed upload types (SECURITY: never accept arbitrary files like .php).
    // Includes the audio formats browsers produce for recorded voice notes.
    private const UPLOAD_MIMES = 'jpg,jpeg,png,gif,webp,pdf,txt,csv,doc,docx,xls,xlsx,ppt,pptx,zip,'
        . 'mp3,m4a,wav,ogg,oga,opus,weba,webm,mpga,mp4';

    public function index(Request $request)
    {
        $base = Ticket::query();
        $this->applyCommonFilters($base, $request);
        $this->applyDepartmentScope($base, $request->user());

        // FIX: count EVERY status (one grouped query) so the status boxes
        // always add up to "All". Previously only 6 statuses were counted,
        // so Ready for Rollout / Waiting Information / Invalid /
        // To be Discussed showed 0 while All included them.
        $grouped = (clone $base)
            ->reorder()
            ->select('status', DB::raw('COUNT(*) as aggregate'))
            ->groupBy('status')
            ->pluck('aggregate', 'status');

        $counts = [];
        foreach (self::STATUSES as $status) {
            $counts[$status] = (int) ($grouped[$status] ?? 0);
        }
        $counts['All'] = array_sum($counts);

        if ($request->filled('status')) {
            $base->where('status', $request->string('status'));
        }

        $tickets = $base->with(['project', 'creator', 'assignedUser', 'milestoneRelation'])
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Ticket $t) => $this->transformListItem($t))
            ->values();

        return response()->json(['tickets' => $tickets, 'counts' => $counts]);
    }

    // POST /api/admin/tickets
    public function store(Request $request)
    {
        $data = $request->validate([
            'project_id'      => ['required', 'exists:projects,id'],
            'heading'         => ['required', 'string', 'max:255'],
            'description'     => ['nullable', 'string'],
            'priority'        => ['nullable', 'in:Highest,High,Normal,Low,Lowest'],
            'permission_type' => ['nullable', 'in:Private,Public'],
            'milestone'       => ['nullable', 'string', 'max:255'],
            'milestone_id'    => ['nullable', 'exists:milestones,id'],
            'estimated_time'  => ['nullable', 'string', 'max:50'],
            'assigned_to'     => ['nullable', 'exists:users,id'],
            'responsible_2'   => ['nullable', 'exists:users,id'],
            'due_date'        => ['nullable', 'date'],
            'due_time'        => ['nullable', 'date_format:H:i'],
            'file'            => ['nullable', 'file', 'max:10240', 'mimes:' . self::UPLOAD_MIMES],
        ]);

        $authUser = $request->user();

        // SECURITY: the user may only raise tickets against projects in
        // their own scope (department / branch / company).
        if (!$this->canAccessProject($authUser, (int) $data['project_id'])) {
            return response()->json([
                'message' => 'You cannot create tickets in this project.',
            ], 403);
        }

        // a plain Employee (user_types_id 5) always raises tickets
        // assigned to themselves by default if they didn't pick anyone.
        if ((int) $authUser->user_types_id === self::EMPLOYEE_TYPE_ID && empty($data['assigned_to'])) {
            $data['assigned_to'] = $authUser->id;
        }

        if (!empty($data['assigned_to']) && !$this->canAssignTicketTo($authUser, (int) $data['assigned_to'])) {
            return response()->json([
                'message' => 'You can only assign tickets to employees in your own department.',
            ], 403);
        }

        if (!empty($data['responsible_2']) && !$this->canSetResponsible2($authUser, (int) $data['responsible_2'])) {
            return response()->json([
                'message' => 'Responsible 2 must be a department head in your own department.',
            ], 403);
        }

        $ticket = Ticket::create([
            'project_id'      => $data['project_id'],
            'heading'         => $data['heading'],
            'description'     => $data['description'] ?? null,
            'priority'        => $data['priority'] ?? 'Normal',
            'permission_type' => $data['permission_type'] ?? 'Private',
            'milestone'       => $data['milestone'] ?? null,
            'milestone_id'    => $data['milestone_id'] ?? null,
            'estimated_time'  => $data['estimated_time'] ?? null,
            'assigned_to'     => $data['assigned_to'] ?? null,
            'responsible_2'   => $data['responsible_2'] ?? null,
            'due_date'        => $data['due_date'] ?? null,
            'due_time'        => $data['due_time'] ?? null,
            'status'          => 'New',
            'created_by'      => $authUser->id,
        ]);

        $attachment = null;

        if ($request->hasFile('file')) {
            $file = $request->file('file');
            $path = $file->store("tickets/{$ticket->id}", 'public');
            $attachment = TicketAttachment::create([
                'ticket_id'     => $ticket->id,
                'uploaded_by'   => $authUser->id,
                'original_name' => $file->getClientOriginalName(),
                'path'          => $path,
                'size'          => $file->getSize(),
            ]);
        }

        if ($ticket->assigned_to) {
            $this->sendAssignedMail($ticket);
        }

        // Notify the AI automation service.
        // NOTE: with QUEUE_CONNECTION=sync this runs INSIDE the request, so
        // it is wrapped in try/catch: a webhook failure must never turn a
        // successfully created ticket into a 500. Use a real queue driver
        // (database) + worker to get true background delivery and retries.
        $ticket->loadMissing('project');
        if ($ticket->project) {
            try {
                SendTicketWebhook::dispatch('ticket.created', $ticket->code, strtolower($ticket->project->name));
            } catch (\Throwable $e) {
                report($e);
            }
        }

        return response()->json([
            'id'         => $ticket->code,
            'attachment' => $attachment ? [
                'id'   => $attachment->id,
                'name' => $attachment->original_name,
                'path' => $attachment->path,
                'url'  => $attachment->url,
                'size' => $attachment->size,
            ] : null,
        ], 201);
    }

    // GET /api/admin/tickets/{ticket}
    public function show(Request $request, Ticket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        return response()->json($this->transformDetail($ticket));
    }

    // PUT /api/admin/tickets/{ticket}
    public function update(Request $request, Ticket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        $data = $request->validate([
            'project_id'       => ['sometimes', 'exists:projects,id'],
            'heading'          => ['sometimes', 'string', 'max:255'],
            'description'      => ['nullable', 'string'],
            'status'           => ['sometimes', 'in:' . implode(',', self::STATUSES)],
            'priority'         => ['sometimes', 'in:' . implode(',', self::PRIORITIES)],
            'permission_type'  => ['sometimes', 'in:Private,Public'],
            'milestone'        => ['nullable', 'string', 'max:255'],
            'milestone_id'     => ['nullable', 'exists:milestones,id'],
            'estimated_time'   => ['nullable', 'string', 'max:50'],
            'assigned_to'      => ['nullable', 'exists:users,id'],
            'responsible_2'    => ['nullable', 'exists:users,id'],
            'due_date'         => ['nullable', 'date'],
            'due_time'         => ['nullable', 'date_format:H:i'],
            'total_worked_hrs' => ['sometimes', 'nullable', 'numeric', 'min:0'],
        ]);

        // SECURITY: moving a ticket to another project must also stay
        // inside the user's own scope.
        if (array_key_exists('project_id', $data)
            && !$this->canAccessProject($request->user(), (int) $data['project_id'])) {
            return response()->json([
                'message' => 'You cannot move tickets into this project.',
            ], 403);
        }

        if (array_key_exists('assigned_to', $data) && !empty($data['assigned_to'])
            && !$this->canAssignTicketTo($request->user(), (int) $data['assigned_to'])) {
            return response()->json([
                'message' => 'You can only assign tickets to employees in your own department.',
            ], 403);
        }

        if (array_key_exists('responsible_2', $data) && !empty($data['responsible_2'])
            && !$this->canSetResponsible2($request->user(), (int) $data['responsible_2'])) {
            return response()->json([
                'message' => 'Responsible 2 must be a department head in your own department.',
            ], 403);
        }

        // When the milestone changes, clear the old free-text milestone,
        // otherwise selecting "None" would still show the old text.
        if (array_key_exists('milestone_id', $data)) {
            $data['milestone'] = null;
        }

        $wasAssignedTo = $ticket->assigned_to;

        // Activity log entries for fields edited via PUT.
        $labels = [
            'due_date'         => 'Due date',
            'due_time'         => 'Due time',
            'permission_type'  => 'Permission',
            'estimated_time'   => 'Estimated time',
            'milestone_id'     => 'Milestone',
            'total_worked_hrs' => 'Total worked hrs',
        ];

        $display = function (string $field, $value) {
            if ($value === null || $value === '') {
                return null;
            }
            return $field === 'milestone_id'
                ? optional(Milestone::find($value))->name
                : (string) $value;
        };

        $activities = [];
        foreach ($labels as $field => $label) {
            if (!array_key_exists($field, $data)) {
                continue;
            }

            $old = $field === 'due_date'
                ? optional($ticket->due_date)->toDateString()
                : $ticket->$field;

            // DB returns "14:30:00" but the browser sends "14:30";
            // normalise so it doesn't log a false change every time.
            if ($field === 'due_time' && $old) {
                $old = substr($old, 0, 5);
            }

            $new = $data[$field];

            if ((string) $old === (string) $new) {
                continue;
            }

            $activities[] = [
                'field'     => $field,
                'label'     => $label,
                'old_value' => $display($field, $old),
                'new_value' => $display($field, $new),
            ];
        }

        DB::transaction(function () use ($request, $ticket, $data, $activities) {
            $ticket->update($data);

            if ($activities) {
                $comment = TicketComment::create([
                    'ticket_id' => $ticket->id,
                    'user_id'   => $request->user()->id,
                    'message'   => null,
                ]);
                foreach ($activities as $a) {
                    TicketActivity::create($a + [
                        'ticket_id'         => $ticket->id,
                        'ticket_comment_id' => $comment->id,
                    ]);
                }
            }
        });

        if (array_key_exists('assigned_to', $data) && !empty($data['assigned_to'])
            && (int) $data['assigned_to'] !== (int) $wasAssignedTo) {
            $this->sendAssignedMail($ticket->fresh());
        }

        return response()->json($this->transformDetail($ticket));
    }

    public function destroy(Request $request, Ticket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        if (!$this->isPrivileged($request->user())) {
            return response()->json(['message' => 'Only an admin can delete tickets.'], 403);
        }

        foreach ($ticket->attachments as $attachment) {
            Storage::disk('public')->delete($attachment->path);
        }

        $ticket->delete(); // cascades to comments/activities/attachments rows
        return response()->json(null, 204);
    }

    // ══════════════════════════════════════════════════════════
    // POST /api/admin/tickets/{ticket}/comments   (multipart/form-data)
    // ══════════════════════════════════════════════════════════
    public function addComment(Request $request, Ticket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        $data = $request->validate([
            'message'          => ['nullable', 'string'],
            'file'             => ['nullable', 'file', 'max:10240', 'mimes:' . self::UPLOAD_MIMES], // 10 MB
            'status'           => ['nullable', 'in:' . implode(',', self::STATUSES)],
            'priority'         => ['nullable', 'in:' . implode(',', self::PRIORITIES)],
            'assigned_to'      => ['nullable', 'exists:users,id'],
            'responsible_2'    => ['nullable', 'exists:users,id'],
            'total_worked_hrs' => ['nullable', 'numeric', 'min:0'],
        ]);

        // XSS hardening: the message is rich-text HTML. Sanitize before storing.
        if (array_key_exists('message', $data) && $data['message'] !== null) {
            $data['message'] = $this->sanitizeHtml($data['message']);
        }

        $hasMessage = filled($data['message'] ?? null);
        $hasFile = $request->hasFile('file');
        $statusChanged = filled($data['status'] ?? null) && $data['status'] !== $ticket->status;
        $priorityChanged = filled($data['priority'] ?? null) && $data['priority'] !== $ticket->priority;
        $assignChanged = filled($data['assigned_to'] ?? null) && (int) $data['assigned_to'] !== (int) $ticket->assigned_to;
        $responsible2Changed = filled($data['responsible_2'] ?? null) && (int) $data['responsible_2'] !== (int) $ticket->responsible_2;
        $hasHours = array_key_exists('total_worked_hrs', $data) && $data['total_worked_hrs'] !== null;

        if (!$hasMessage && !$hasFile && !$statusChanged && !$priorityChanged && !$assignChanged && !$responsible2Changed && !$hasHours) {
            return response()->json(['message' => 'Add a comment, a file, or change a field first.'], 422);
        }

        if ($assignChanged && !$this->canAssignTicketTo($request->user(), (int) $data['assigned_to'])) {
            return response()->json([
                'message' => 'You can only assign tickets to employees in your own department.',
            ], 403);
        }

        if ($responsible2Changed && !$this->canSetResponsible2($request->user(), (int) $data['responsible_2'])) {
            return response()->json([
                'message' => 'Responsible 2 must be a department head in your own department.',
            ], 403);
        }

        $comment = DB::transaction(function () use ($request, $ticket, $data, $hasMessage, $hasFile, $statusChanged, $priorityChanged, $assignChanged, $responsible2Changed, $hasHours) {
            $comment = TicketComment::create([
                'ticket_id' => $ticket->id,
                'user_id'   => $request->user()->id,
                'message'   => $hasMessage ? $data['message'] : null,
            ]);

            if ($statusChanged) {
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'status',
                    'label'             => 'Status',
                    'old_value'         => $ticket->status,
                    'new_value'         => $data['status'],
                ]);
                $ticket->status = $data['status'];
            }

            if ($priorityChanged) {
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'priority',
                    'label'             => 'Priority',
                    'old_value'         => $ticket->priority,
                    'new_value'         => $data['priority'],
                ]);
                $ticket->priority = $data['priority'];
            }

            if ($assignChanged) {
                // `users` table has no `name` column; display name is `username`.
                $oldName = optional($ticket->assignedUser)->username;
                $newUser = User::find($data['assigned_to']);
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'assigned_to',
                    'label'             => 'Assigned to',
                    'old_value'         => $oldName,
                    'new_value'         => optional($newUser)->username,
                ]);
                $ticket->assigned_to = $data['assigned_to'];
            }

            if ($responsible2Changed) {
                $oldName = optional($ticket->responsible2User)->username;
                $newUser = User::find($data['responsible_2']);
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'responsible_2',
                    'label'             => 'Responsible 2',
                    'old_value'         => $oldName,
                    'new_value'         => optional($newUser)->username,
                ]);
                $ticket->responsible_2 = $data['responsible_2'];
            }

            if ($hasHours) {
                $old = (float) $ticket->total_worked_hrs;
                $new = $old + (float) $data['total_worked_hrs']; // hours are LOGGED (added), not overwritten
                TicketActivity::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'field'             => 'total_worked_hrs',
                    'label'             => 'Hours logged',
                    'old_value'         => (string) $old,
                    'new_value'         => (string) $new,
                ]);
                $ticket->total_worked_hrs = $new;
            }

            if ($statusChanged || $priorityChanged || $assignChanged || $responsible2Changed || $hasHours) {
                $ticket->save();
            }

            if ($hasFile) {
                $file = $request->file('file');
                $path = $file->store("tickets/{$ticket->id}", 'public');
                TicketAttachment::create([
                    'ticket_id'         => $ticket->id,
                    'ticket_comment_id' => $comment->id,
                    'uploaded_by'       => $request->user()->id,
                    'original_name'     => $file->getClientOriginalName(),
                    'path'              => $path,
                    'size'              => $file->getSize(),
                ]);
            }

            return $comment;
        });

        if ($assignChanged) {
            $this->sendAssignedMail($ticket->fresh());
        }

        if ($hasMessage || $hasFile) {
            $this->sendReplyMail($ticket->fresh(), $comment, $request->user()->id);
        }

        return response()->json(['id' => $comment->id], 201);
    }

    // PUT /api/admin/tickets/{ticket}/comments/{comment}
    public function updateComment(Request $request, Ticket $ticket, TicketComment $comment)
    {
        $this->authorizeTicket($request, $ticket);

        if ((int) $comment->ticket_id !== (int) $ticket->id) {
            abort(404);
        }

        $authUser = $request->user();
        $isOwner = (int) $comment->user_id === (int) $authUser->id;

        if (!$isOwner && !$this->isPrivileged($authUser)) {
            return response()->json(['message' => 'You can only edit your own comments.'], 403);
        }

        $data = $request->validate([
            'message' => ['required', 'string'],
        ]);

        $comment->update(['message' => $this->sanitizeHtml($data['message'])]);

        return response()->json([
            'id'      => $comment->id,
            'message' => $comment->message,
        ]);
    }

    // DELETE /api/admin/tickets/{ticket}/comments/{comment}  (admins only)
    public function destroyComment(Request $request, Ticket $ticket, TicketComment $comment)
    {
        $this->authorizeTicket($request, $ticket);

        if ((int) $comment->ticket_id !== (int) $ticket->id) {
            abort(404);
        }

        if (!$this->isPrivileged($request->user())) {
            return response()->json(['message' => 'Only an admin can delete comments.'], 403);
        }

        DB::transaction(function () use ($comment) {
            if ($comment->attachment) {
                Storage::disk('public')->delete($comment->attachment->path);
                $comment->attachment->delete();
            }
            $comment->activities()->delete();
            $comment->delete();
        });

        return response()->json(null, 204);
    }

    // DELETE /api/admin/tickets/{ticket}/attachments/{attachment}
    public function deleteAttachment(Request $request, Ticket $ticket, TicketAttachment $attachment)
    {
        $this->authorizeTicket($request, $ticket);

        if ((int) $attachment->ticket_id !== (int) $ticket->id) {
            abort(404);
        }

        $authUser = $request->user();
        $isOwner = (int) $attachment->uploaded_by === (int) $authUser->id;

        if (!$isOwner && !$this->isPrivileged($authUser)) {
            return response()->json(['message' => 'You can only delete attachments you uploaded.'], 403);
        }

        Storage::disk('public')->delete($attachment->path);
        $attachment->delete();

        return response()->json(null, 204);
    }

    // POST /api/admin/tickets/{ticket}/attachments
    public function uploadAttachment(Request $request, Ticket $ticket)
    {
        $this->authorizeTicket($request, $ticket);

        $request->validate([
            'file' => ['required', 'file', 'max:10240', 'mimes:' . self::UPLOAD_MIMES],
        ]);

        $file = $request->file('file');
        $path = $file->store("tickets/{$ticket->id}", 'public');

        $attachment = TicketAttachment::create([
            'ticket_id'     => $ticket->id,
            'uploaded_by'   => $request->user()->id,
            'original_name' => $file->getClientOriginalName(),
            'path'          => $path,
            'size'          => $file->getSize(),
        ]);

        return response()->json([
            'id'   => $attachment->id,
            'name' => $attachment->original_name,
            'url'  => $attachment->url,
            'size' => $attachment->size,
        ], 201);
    }

    // GET /api/my-tickets
    public function myTickets(Request $request)
    {
        $activeDeptId = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($request->user());

        $tickets = Ticket::with(['project', 'creator', 'assignedUser', 'milestoneRelation'])
            ->where('assigned_to', $request->user()->id)
            ->whereHas('project', function ($q) use ($activeDeptId) {
                $q->where('department_id', $activeDeptId);
            })
            ->orderByDesc('created_at')
            ->get()
            ->map(fn (Ticket $t) => $this->transformListItem($t))
            ->values();

        return response()->json(['tickets' => $tickets]);
    }

    public function activityReport(Request $request)
    {
        $request->validate([
            'from_date' => ['required', 'date'],
            'to_date'   => ['required', 'date'],
            'user_id'   => ['nullable', 'exists:users,id'],
        ]);

        $from = $request->date('from_date')->startOfDay();
        $to   = $request->date('to_date')->endOfDay();

        $commentsQuery = TicketComment::query()
            ->with(['user', 'ticket', 'activities'])
            ->whereBetween('created_at', [$from, $to])
            ->whereHas('ticket', function (Builder $q) use ($request) {
                $this->applyDepartmentScope($q, $request->user());
            });

        if ($request->filled('user_id')) {
            $commentsQuery->where('user_id', $request->integer('user_id'));
        }

        $comments = $commentsQuery->orderByDesc('created_at')->get();

        $typeForField = [
            'status'           => 'status',
            'priority'         => 'priority',
            'assigned_to'      => 'assign',
            'responsible_2'    => 'responsible2',
            'total_worked_hrs' => 'hours',
        ];

        $rows = collect();

        foreach ($comments as $comment) {
            $ticket = $comment->ticket;
            if (!$ticket) {
                continue;
            }

            $userName = optional($comment->user)->username;
            $time = $comment->created_at->format('d M Y, h:i A');

            if (filled($comment->message)) {
                $plainMessage = trim(html_entity_decode(strip_tags($comment->message), ENT_QUOTES));
                $hasImage = (bool) preg_match('/<img\b/i', $comment->message);

                if ($plainMessage !== '') {
                    $summary = Str::limit($plainMessage, 160);
                } elseif ($hasImage) {
                    $summary = '📷 Sent an image';
                } else {
                    $summary = null;
                }

                $rows->push([
                    'user'         => $userName,
                    'type'         => 'comment',
                    'ticket_id'    => $ticket->code,
                    'ticket_title' => $ticket->heading,
                    'summary'      => $summary,
                    'old_value'    => null,
                    'new_value'    => null,
                    'time'         => $time,
                    'sort'         => $comment->created_at,
                ]);
            }

            if ($comment->attachment) {
                $rows->push([
                    'user'         => $userName,
                    'type'         => 'attachment',
                    'ticket_id'    => $ticket->code,
                    'ticket_title' => $ticket->heading,
                    'summary'      => 'Attached ' . $comment->attachment->original_name,
                    'old_value'    => null,
                    'new_value'    => null,
                    'time'         => $time,
                    'sort'         => $comment->created_at,
                ]);
            }

            foreach ($comment->activities as $activity) {
                $rows->push([
                    'user'         => $userName,
                    'type'         => $typeForField[$activity->field] ?? 'other',
                    'ticket_id'    => $ticket->code,
                    'ticket_title' => $ticket->heading,
                    'summary'      => null,
                    'old_value'    => $activity->old_value,
                    'new_value'    => $activity->new_value,
                    'time'         => $time,
                    'sort'         => $comment->created_at,
                ]);
            }
        }

        $rows = $rows->sortByDesc('sort')->map(function ($r) {
            unset($r['sort']);
            return $r;
        })->values();

        return response()->json(['rows' => $rows]);
    }

    // ══════════════════════════════════════════════════════════
    // AUTHORIZATION HELPERS
    // ══════════════════════════════════════════════════════════

    private function isPrivileged($authUser): bool
    {
        return in_array((int) $authUser->user_types_id, self::PRIVILEGED_TYPE_IDS, true);
    }

    /**
     * Central guard used by every single-ticket endpoint.
     * Returns 404 (not 403) so ticket codes can't be probed for existence.
     */
    private function authorizeTicket(Request $request, Ticket $ticket): void
    {
        abort_unless($this->canAccessTicket($request->user(), $ticket), 404);
    }

    /**
     * A user can access a ticket if they are directly involved in it
     * (creator / assignee / responsible 2), OR the ticket's project sits
     * inside their visibility scope (same rules as the list endpoint).
     * The "involved" check matters because assignment is intentionally
     * unrestricted, so an assignee may live in another department.
     */
    private function canAccessTicket($authUser, Ticket $ticket): bool
    {
        $uid = (int) $authUser->id;

        if ($uid === (int) $ticket->created_by
            || $uid === (int) $ticket->assigned_to
            || $uid === (int) $ticket->responsible_2) {
            return true;
        }

        $deptIds = $this->resolveScopedDeptIds($authUser);

        if ($deptIds === null) {
            return true; // Super Admin
        }

        if (empty($deptIds)) {
            return false;
        }

        $projectDeptId = DB::table('projects')
            ->where('id', $ticket->project_id)
            ->value('department_id');

        return $projectDeptId !== null && in_array((int) $projectDeptId, $deptIds, true);
    }

    /**
     * Can this user file/move tickets in the given project?
     */
    private function canAccessProject($authUser, int $projectId): bool
    {
        $deptIds = $this->resolveScopedDeptIds($authUser);

        if ($deptIds === null) {
            return true; // Super Admin
        }

        if (empty($deptIds)) {
            return false;
        }

        $projectDeptId = DB::table('projects')->where('id', $projectId)->value('department_id');

        return $projectDeptId !== null && in_array((int) $projectDeptId, $deptIds, true);
    }

    /**
     * Returns the department ids the user may see:
     *   null  => unrestricted (Super Admin)
     *   []    => nothing (fail closed)
     *   [ids] => those departments only
     */
    private function resolveScopedDeptIds($authUser): ?array
    {
        $typeId = (int) $authUser->user_types_id;

        if ($typeId === 1) {
            return null;
        }

        if ($typeId === 2) {
            $companyIds = DB::table('company_users')
                ->where('users_id', $authUser->id)
                ->pluck('company_id');

            return $companyIds->isEmpty()
                ? []
                : array_map('intval', DB::table('department')
                    ->whereIn('company_id', $companyIds)
                    ->pluck('id')
                    ->all());
        }

        if ($typeId === 3) {
            $branchIds = DB::table('branch_users')
                ->where('users_id', $authUser->id)
                ->pluck('branch_id');

            return $branchIds->isEmpty()
                ? []
                : array_map('intval', DB::table('department')
                    ->whereIn('branch_id', $branchIds)
                    ->pluck('id')
                    ->all());
        }

        if (in_array($typeId, [self::DEPT_ADMIN_TYPE_ID, self::EMPLOYEE_TYPE_ID], true)) {
            // ONLY the currently ACTIVE department (set via /switch-department)
            $activeDeptId = \App\Services\EmployeeDepartmentResolver::activeDepartmentId($authUser);
            return $activeDeptId ? [(int) $activeDeptId] : [];
        }

        return []; // unknown role — fail closed
    }

    // restricts which TICKETS are visible in list queries. Read-only scope.
    private function applyDepartmentScope(Builder $query, $authUser): void
    {
        $deptIds = $this->resolveScopedDeptIds($authUser);

        if ($deptIds === null) {
            return; // Super Admin — no restriction
        }

        if (empty($deptIds)) {
            $query->whereRaw('1 = 0');
            return;
        }

        $query->whereHas('project', function (Builder $q) use ($deptIds) {
            $q->whereIn('department_id', $deptIds);
        });
    }

    // Assignment is intentionally unrestricted for every role.
    // Kept as a named method so a restriction can be added in one place later.
    private function canAssignTicketTo($authUser, int $assignedToId): bool
    {
        return true;
    }

    // Responsible 2 is intentionally unrestricted for every role.
    private function canSetResponsible2($authUser, int $responsibleId): bool
    {
        return true;
    }

    /**
     * Sanitize rich-text HTML before storing (stored-XSS protection).
     * Uses mews/purifier if installed (composer require mews/purifier).
     * Fallback: strips <script>/<style>/<iframe>-style tags, on* handlers
     * and javascript: URLs. The fallback is a stopgap, not a full sanitizer.
     */
    private function sanitizeHtml(string $html): string
    {
        if (function_exists('clean')) {
            return clean($html);
        }

        $html = preg_replace('#<(script|style|iframe|object|embed|link|meta)\b[^>]*>.*?</\1>#is', '', $html);
        $html = preg_replace('#<(script|style|iframe|object|embed|link|meta)\b[^>]*/?>#is', '', $html);
        $html = preg_replace('/\son\w+\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $html);
        $html = preg_replace('/(href|src)\s*=\s*(["\'])\s*javascript:[^"\']*\2/i', '$1=$2#$2', $html);

        return $html;
    }

    // ══════════════════════════════════════════════════════════
    // FILTERS / MAIL / TRANSFORMERS
    // ══════════════════════════════════════════════════════════

    private function applyCommonFilters(Builder $query, Request $request): void
    {
        if ($request->filled('project_id')) {
            $query->where('project_id', $request->integer('project_id'));
        }

        if ($request->filled('priority')) {
            $query->where('priority', $request->string('priority'));
        }

        if ($request->filled('milestone_id')) {
            $query->where('milestone_id', $request->integer('milestone_id'));
        }

        if ($request->filled('assigned_to')) {
            if ((string) $request->query('assigned_to') === 'unassigned') {
                $query->whereNull('assigned_to');
            } else {
                $query->where('assigned_to', $request->integer('assigned_to'));
            }
        }

        // Active/Fixed/Today master toggle.
        if ($request->filled('view')) {
            $view = (string) $request->query('view');
            if ($view === 'active') {
                $query->where('status', '!=', 'Fixed');
            } elseif ($view === 'fixed') {
                $query->where('status', 'Fixed');
            } elseif ($view === 'today') {
                $today = now()->toDateString();
                $query->where(function (Builder $q) use ($today) {
                    $q->whereDate('due_date', $today)
                      ->orWhereDate('created_at', $today);
                });
            }
        }

        if ($request->filled('search')) {
            $search = (string) $request->query('search');
            $query->where(function (Builder $q) use ($search) {
                $q->where('heading', 'like', "%{$search}%")
                    ->orWhereHas('creator', fn (Builder $q2) => $q2->where('username', 'like', "%{$search}%"));
            });
        }
    }

    private function sendAssignedMail(Ticket $ticket): void
    {
        if (!$ticket->assigned_to) {
            return;
        }

        $assignee = $ticket->assignedUser ?? User::find($ticket->assigned_to);

        if (!$assignee || !$assignee->email) {
            return;
        }

        try {
            Mail::to($assignee->email)->send(new TicketAssignedMail($ticket->load('project', 'assignedUser')));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function sendReplyMail(Ticket $ticket, TicketComment $comment, int $commenterId): void
    {
        $recipients = collect([$ticket->creator, $ticket->assignedUser])
            ->filter()
            ->reject(fn (User $u) => (int) $u->id === $commenterId)
            ->unique('id')
            ->pluck('email')
            ->filter()
            ->values();

        if ($recipients->isEmpty()) {
            return;
        }

        try {
            Mail::to($recipients->all())->send(new TicketReplyMail($ticket->load('project'), $comment->load('user')));
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function transformListItem(Ticket $t): array
    {
        return [
            'id'           => $t->code,
            'title'        => $t->heading,
            'reported_by'  => optional($t->creator)->username,
            'project_id'   => $t->project_id,
            'project_name' => optional($t->project)->name,
            'status'       => $t->status,
            'priority'     => $t->priority,
            'assigned_to'  => optional($t->assignedUser)->username,
            'due_date'     => optional($t->due_date)->toDateString(),
            'due_time'     => $t->due_time ? substr($t->due_time, 0, 5) : null,
            'milestone'    => optional($t->milestoneRelation)->name ?? $t->milestone,
            'milestone_id' => $t->milestone_id,
        ];
    }

    private function transformDetail(Ticket $t): array
    {
        $t->load([
            'project', 'creator', 'assignedUser', 'responsible2User', 'milestoneRelation',
            'comments.user', 'comments.activities', 'comments.attachment',
            'attachments',
        ]);

        $comments = $t->comments->map(function (TicketComment $c) {
            return [
                'id'      => $c->id,
                'user'    => optional($c->user)->username,
                'user_id' => $c->user_id,
                'time'    => $c->created_at->format('d M Y, h:i A'),
                'message' => $c->message,
                'activities' => $c->activities->map(fn (TicketActivity $a) => [
                    'label'     => $a->label,
                    'old_value' => $a->old_value,
                    'new_value' => $a->new_value,
                ])->values(),
                'attachment' => $c->attachment ? [
                    'id'   => $c->attachment->id,
                    'name' => $c->attachment->original_name,
                    'url'  => $c->attachment->url,
                    'size' => $c->attachment->size,
                ] : null,
            ];
        })->values();

        $attachments = $t->attachments->map(fn (TicketAttachment $a) => [
            'id'   => $a->id,
            'name' => $a->original_name,
            'url'  => $a->url,
            'size' => $a->size,
        ])->values();

        return [
            'id'               => $t->code,
            'title'            => $t->heading,
            'description'      => $t->description ? preg_split('/\n\s*\n/', trim($t->description)) : [],
            'created_on'       => $t->created_at->format('d M Y'),
            'reported_by'      => optional($t->creator)->username,
            'created_by'       => $t->created_by,
            'status'           => $t->status,
            'priority'         => $t->priority,
            'assigned_to'      => optional($t->assignedUser)->username,
            'assigned_to_id'   => $t->assigned_to,
            'project_id'       => $t->project_id,
            'project_name'     => optional($t->project)->name,
            'milestone'        => optional($t->milestoneRelation)->name ?? $t->milestone,
            'milestone_id'     => $t->milestone_id,
            'permission_type'  => $t->permission_type,
            'due_date'         => optional($t->due_date)->toDateString(),
            'due_time'         => $t->due_time ? substr($t->due_time, 0, 5) : null,
            'estimated_time'   => $t->estimated_time,
            'responsible_2'    => optional($t->responsible2User)->username,
            'responsible_2_id' => $t->responsible_2,
            'total_worked_hrs' => (string) $t->total_worked_hrs,
            'comments'         => $comments,
            'attachments'      => $attachments,
        ];
    }
}