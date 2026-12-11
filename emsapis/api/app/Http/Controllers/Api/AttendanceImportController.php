<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AttendanceExcelMapping;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use PhpOffice\PhpSpreadsheet\IOFactory;

/**
 * Device (external punching machine) Excel -> users_logs
 *
 *  1. employees()       : EMS employees of company/branch/department (+ saved mapping)
 *  2. excelEmployees()  : reads the uploaded Excel and returns the unique people in it
 *  3. saveMappings()    : saves EMS employee <-> Excel person mapping
 *  4. mappings()        : lists saved mappings
 *  5. upload()          : dry_run=1 => preview, otherwise inserts rows into users_logs
 */
class AttendanceImportController extends Controller
{
    /**
     * Table the Excel punches are written to.
     * Testing : ATTENDANCE_IMPORT_TABLE=users_logs_copy
     * Live    : ATTENDANCE_IMPORT_TABLE=users_logs   (default)
     */
    private function logTable(): string
    {
        return env('ATTENDANCE_IMPORT_TABLE', 'users_logs');
    }

    /* ───────────────────────── Access control ───────────────────────── */

    private function guard(?int $companyId = null)
    {
        $u = Auth::user();
        if (!$u || !in_array((int) $u->user_types_id, [1, 2, 3, 4], true)) {
            abort(response()->json(['status' => false, 'message' => 'Not allowed.'], 403));
        }

        if ($companyId && (int) $u->user_types_id !== 1) {
            $ok = false;

            if ((int) $u->user_types_id === 2) {
                $ok = DB::table('company_users')
                    ->where('users_id', $u->id)->where('company_id', $companyId)->exists();
            } elseif ((int) $u->user_types_id === 4) { // Department admin
                $deptIds = $this->deptAdminDepartments($u);
                $ok = $deptIds && DB::table('department')
                    ->whereIn('id', $deptIds)->where('company_id', $companyId)->exists();
            } else { // Branch manager
                $col = Schema::hasColumn('branch_user', 'user_id') ? 'user_id' : 'users_id';
                $branchIds = DB::table('branch_user')->where($col, $u->id)->pluck('branch_id');
                $ok = DB::table('branch')->whereIn('id', $branchIds)->where('company_id', $companyId)->exists();
            }

            if (!$ok) {
                abort(response()->json(['status' => false, 'message' => 'You do not have access to this company.'], 403));
            }
        }

        return $u;
    }

    /** Department ids a Department Admin (user_types_id 4) may work with. */
    private function deptAdminDepartments($u): array
    {
        $ids = DB::table('user_department_assignments')->where('users_id', $u->id)->pluck('department_id')->all();
        if (!$ids && !empty($u->department_id)) $ids = [(int) $u->department_id];
        return array_map('intval', $ids);
    }

    /**
     * Department Admin: only their own department(s).
     * Returns null for other roles (no extra restriction).
     */
    private function allowedDepartments($u, Request $request): ?array
    {
        if ((int) $u->user_types_id !== 4) return null;
        $allowed = $this->deptAdminDepartments($u);
        if ($request->filled('department_id') && !in_array((int) $request->department_id, $allowed, true)) {
            abort(response()->json(['status' => false, 'message' => 'You can only use your own department.'], 403));
        }
        return $allowed ?: [0];
    }

    /* ───────────────────────── 1. EMS employees ───────────────────────── */

    public function employees(Request $request)
    {
        $request->validate(['company_id' => 'required|integer']);
        $companyId = (int) $request->company_id;
        $me   = $this->guard($companyId);
        $deps = $this->allowedDepartments($me, $request);

        $q = DB::table('users')
            ->leftJoin('department', 'department.id', '=', 'users.department_id')
            ->leftJoin('attendance_excel_mappings as m', 'm.user_id', '=', 'users.id')
            ->where('users.company_id', $companyId)
            ->where('users.del_status', 0)
            ->select(
                'users.id', 'users.username', 'users.serialnumber', 'users.fingerprint_id',
                'users.department_id', 'department.department_name',
                'm.excel_person_id', 'm.excel_name'
            )
            ->orderBy('users.username');

        if ($deps !== null) $q->whereIn('users.department_id', $deps);
        if ($request->filled('branch_id'))     $q->where('users.branch_id', $request->branch_id);
        if ($deps !== null) $q->whereIn('users.department_id', $deps);
        if ($request->filled('department_id')) $q->where('users.department_id', $request->department_id);

        return response()->json(['status' => true, 'data' => $q->get()]);
    }

    /* ───────────────────────── 2. Excel employees ───────────────────────── */

    public function excelEmployees(Request $request)
    {
        $this->guard();
        $request->validate(['file' => 'required|file|max:20480']);

        try {
            $rows = $this->parseExcel($request->file('file')->getRealPath());
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }

        $people = [];
        foreach ($rows as $r) {
            if ($r['key'] === '' || isset($people[$r['key']])) continue;
            $people[$r['key']] = [
                'person_id'  => $r['key'],
                'name'       => $r['name'],
                'department' => $r['department'],
            ];
        }

        return response()->json(['status' => true, 'data' => array_values($people), 'total_rows' => count($rows)]);
    }

    /* ───────────────────────── 3. Save mappings ───────────────────────── */

    public function saveMappings(Request $request)
    {
        $request->validate([
            'company_id'                    => 'required|integer',
            'mappings'                      => 'array',
            'mappings.*.user_id'            => 'required|integer',
            'mappings.*.excel_person_id'    => 'required|string|max:100',
            'mappings.*.excel_name'         => 'nullable|string|max:150',
            'unmap_user_ids'                => 'array',
            'unmap_user_ids.*'              => 'integer',
        ]);

        $companyId = (int) $request->company_id;
        $me        = $this->guard($companyId);
        $items     = $request->input('mappings', []);

        if ((int) $me->user_types_id === 4) {
            $allowed = $this->deptAdminDepartments($me);
            $touch   = array_merge(array_column($items, 'user_id'), $request->input('unmap_user_ids', []));
            $bad = $touch ? DB::table('users')->whereIn('id', $touch)->whereNotIn('department_id', $allowed ?: [0])->exists() : false;
            if ($bad) {
                return response()->json(['status' => false, 'message' => 'You can only map employees of your own department.'], 403);
            }
        }

        // same Excel person selected for 2 employees?
        $ids = array_column($items, 'excel_person_id');
        if (count($ids) !== count(array_unique($ids))) {
            return response()->json(['status' => false,
                'message' => 'Same Excel employee is selected for more than one employee.'], 422);
        }

        // Excel person already mapped to someone else?
        foreach ($items as $it) {
            $clash = AttendanceExcelMapping::where('company_id', $companyId)
                ->where('excel_person_id', $it['excel_person_id'])
                ->where('user_id', '!=', $it['user_id'])
                ->first();
            if ($clash) {
                $other = DB::table('users')->where('id', $clash->user_id)->value('username');
                return response()->json(['status' => false,
                    'message' => "Excel ID {$it['excel_person_id']} is already mapped to {$other}."], 422);
            }
        }

        DB::transaction(function () use ($items, $request, $companyId, $me) {
            if ($request->filled('unmap_user_ids')) {
                AttendanceExcelMapping::where('company_id', $companyId)
                    ->whereIn('user_id', $request->unmap_user_ids)->delete();
            }

            foreach ($items as $it) {
                $user = DB::table('users')->where('id', $it['user_id'])->first();
                if (!$user) continue;

                AttendanceExcelMapping::updateOrCreate(
                    ['user_id' => $it['user_id']],
                    [
                        'company_id'      => $companyId,
                        'branch_id'       => $user->branch_id,
                        'department_id'   => $user->department_id,
                        'excel_person_id' => $it['excel_person_id'],
                        'excel_name'      => $it['excel_name'] ?? null,
                        'created_by'      => $me->id,
                    ]
                );
            }
        });

        return response()->json(['status' => true, 'message' => 'Mapping saved.',
            'saved' => count($items), 'removed' => count($request->input('unmap_user_ids', []))]);
    }

    /* ───────────────────────── 4. List mappings ───────────────────────── */

    public function mappings(Request $request)
    {
        $request->validate(['company_id' => 'required|integer']);
        $companyId = (int) $request->company_id;
        $me   = $this->guard($companyId);
        $deps = $this->allowedDepartments($me, $request);

        $q = DB::table('attendance_excel_mappings as m')
            ->join('users', 'users.id', '=', 'm.user_id')
            ->where('m.company_id', $companyId)
            ->select('m.id', 'm.user_id', 'users.username', 'm.excel_person_id', 'm.excel_name',
                     'm.branch_id', 'm.department_id')
            ->orderBy('users.username');

        if ($request->filled('branch_id')) $q->where('m.branch_id', $request->branch_id);
        if ($request->filled('department_id')) $q->where('users.department_id', $request->department_id);

        return response()->json(['status' => true, 'data' => $q->get()]);
    }

    /* ───────────────────────── 5. Upload attendance ───────────────────────── */

    public function upload(Request $request)
    {
        $request->validate([
            'company_id' => 'required|integer',
            'file'       => 'required|file|max:20480',
        ]);

        $companyId = (int) $request->company_id;
        $me   = $this->guard($companyId);
        $deps = $this->allowedDepartments($me, $request);
        $dryRun = filter_var($request->input('dry_run', false), FILTER_VALIDATE_BOOLEAN);

        try {
            $rows = $this->parseExcel($request->file('file')->getRealPath());
        } catch (\Throwable $e) {
            return response()->json(['status' => false, 'message' => $e->getMessage()], 422);
        }
        if (!$rows) {
            return response()->json(['status' => false, 'message' => 'No attendance rows found in this file.'], 422);
        }

        // mapping (excel id -> EMS user)
        $mq = DB::table('attendance_excel_mappings as m')
            ->join('users', 'users.id', '=', 'm.user_id')
            ->where('m.company_id', $companyId)
            ->select('m.excel_person_id', 'users.id as user_id', 'users.username', 'users.serialnumber',
                     'users.fingerprint_id', 'users.device_uid', 'users.device_branch', 'users.device_dep');
        if ($request->filled('branch_id')) $mq->where('m.branch_id', $request->branch_id);
        if ($deps !== null) $mq->whereIn('users.department_id', $deps);
        if ($request->filled('department_id')) $mq->where('users.department_id', $request->department_id);

        $map = [];
        foreach ($mq->get() as $m) $map[(string) $m->excel_person_id] = $m;

        $stat = ['total_rows' => count($rows), 'inserted' => 0, 'duplicates' => 0,
                 'no_punch' => 0, 'unmapped_rows' => 0, 'invalid_date' => 0];
        $unmapped = [];
        $prepared = [];

        foreach ($rows as $r) {
            $u = $map[$r['key']] ?? null;
            if (!$u) {
                $stat['unmapped_rows']++;
                $unmapped[$r['key']] = $r['name'];
                continue;
            }

            $date = $this->parseDate($r['date']);
            if (!$date) { $stat['invalid_date']++; continue; }

            $in  = $this->parseTime($r['in']);
            $out = $this->parseTime($r['out']);
            if (!$in) { $stat['no_punch']++; continue; }   // absent / weekend / no check-in

            $prepared[] = [
                'username'       => $u->username,
                'user_id'        => $u->user_id,
                'serialnumber'   => $u->serialnumber ?? 0,
                'fingerprint_id' => $u->fingerprint_id ?? 0,
                'device_uid'     => $u->device_uid ?: 'excel-import',
                'device_branch'  => $u->device_branch,
                'device_dep'     => $u->device_dep,
                'checkindate'    => $date,
                'timein'         => $in,
                'timeout'        => $out ?: '00:00:00',
                'fingerout'      => $out ? 1 : 0,
                'is_edited'      => 0,
                'edited_by'      => null,
                'edited_at'      => null,
            ];
        }

        // skip what is already in users_logs (same user + date + time-in)
        $toInsert = [];
        if ($prepared) {
            $userIds = array_values(array_unique(array_column($prepared, 'user_id')));
            $dates   = array_column($prepared, 'checkindate');
            $exist   = [];
            DB::table($this->logTable())
                ->whereIn('user_id', $userIds)
                ->whereBetween('checkindate', [min($dates), max($dates)])
                ->select('user_id', 'checkindate', 'timein')->get()
                ->each(function ($e) use (&$exist) {
                    $exist[$e->user_id . '|' . $e->checkindate . '|' . $e->timein] = true;
                });

            foreach ($prepared as $p) {
                $k = $p['user_id'] . '|' . $p['checkindate'] . '|' . $p['timein'];
                if (isset($exist[$k])) { $stat['duplicates']++; continue; }
                $exist[$k] = true;
                $toInsert[] = $p;
            }
        }

        if ($dryRun) {
            $stat['will_insert'] = count($toInsert);
        } else {
            DB::transaction(function () use ($toInsert) {
                foreach (array_chunk($toInsert, 500) as $chunk) {
                    DB::table($this->logTable())->insert($chunk);
                }
            });
            $stat['inserted'] = count($toInsert);
        }

        $um = [];
        foreach ($unmapped as $id => $name) $um[] = ['person_id' => $id, 'name' => $name];

        return response()->json([
            'status'   => true,
            'dry_run'  => $dryRun,
            'message'  => $dryRun
                ? 'Preview ready. ' . count($toInsert) . ' punches will be added.'
                : count($toInsert) . ' punches added to attendance.',
            'summary'  => $stat,
            'unmapped' => $um,
        ]);
    }

    /* ───────────────────────── Excel parsing helpers ───────────────────────── */

    /**
     * Works for real .xlsx/.xls/.csv AND for the "fake .xls" (HTML table) that
     * most attendance machines export.
     * Returns: [ ['key','name','department','date','in','out'], ... ]
     */
    private function parseExcel(string $path): array
    {
        $head = strtolower(substr((string) file_get_contents($path, false, null, 0, 1024), 0, 1024));
        $grid = (str_contains($head, '<html') || str_contains($head, '<table') || str_contains($head, '<?xml') && str_contains($head, 'urn:schemas'))
            ? $this->gridFromHtml($path)
            : $this->gridFromSpreadsheet($path);

        // locate header row
        $aliases = [
            'id'   => ['person id', 'personid', 'employee id', 'emp id', 'emp code', 'employee code', 'user id', 'userid', 'id'],
            'name' => ['name', 'employee name', 'person name', 'emp name'],
            'dept' => ['department', 'dept'],
            'date' => ['date', 'attendance date'],
            'in'   => ['check-in', 'check in', 'checkin', 'time in', 'in time', 'in', 'first punch'],
            'out'  => ['check-out', 'check out', 'checkout', 'time out', 'out time', 'out', 'last punch'],
        ];

        $col = null; $start = 0;
        foreach ($grid as $i => $row) {
            $norm = array_map(fn ($c) => strtolower(trim(preg_replace('/\s+/', ' ', (string) $c))), $row);
            $f = [];
            foreach ($aliases as $k => $names) {
                foreach ($norm as $ci => $cell) {
                    if (in_array($cell, $names, true)) { $f[$k] = $ci; break; }
                }
            }
            if (isset($f['in'], $f['date']) && (isset($f['id']) || isset($f['name']))) {
                $col = $f; $start = $i + 1; break;
            }
        }
        if (!$col) {
            throw new \RuntimeException('Could not find the header row (need Person ID / Name, Date, Check-in, Check-out columns).');
        }

        $need = max($col);
        $out = [];
        for ($i = $start, $n = count($grid); $i < $n; $i++) {
            $row = $grid[$i];
            if (count($row) <= $need) continue;                // note / footer lines
            $id   = isset($col['id'])   ? trim((string) $row[$col['id']])   : '';
            $name = isset($col['name']) ? trim((string) $row[$col['name']]) : '';
            $key  = $id !== '' ? $id : $name;
            if ($key === '' || $key === '-') continue;

            $out[] = [
                'key'        => $key,
                'name'       => $name,
                'department' => isset($col['dept']) ? trim((string) $row[$col['dept']]) : '',
                'date'       => trim((string) $row[$col['date']]),
                'in'         => trim((string) $row[$col['in']]),
                'out'        => isset($col['out']) ? trim((string) $row[$col['out']]) : '',
            ];
        }
        return $out;
    }

    /**
     * Device exports are often BROKEN html: a row ends with </tr> but the next
     * <tr> is missing, so a normal DOM/row parser sees only ONE row.
     * So we ignore <tr> completely: take every <td> in order, find the header
     * (Person ID ... Leave) to learn the column count, and cut the cells into rows.
     */
    private function gridFromHtml(string $path): array
    {
        $html = file_get_contents($path);
        preg_match_all('/<t[dh]\b[^>]*>(.*?)<\/t[dh]>/is', $html, $m);
        $cells = array_map(
            fn ($c) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($c), ENT_QUOTES | ENT_HTML5, 'UTF-8'))),
            $m[1]
        );
        $total = count($cells);

        // header start ("Person ID") and header end ("Leave")
        $p = null;
        foreach ($cells as $i => $c) {
            if (in_array(strtolower($c), ['person id', 'employee id', 'emp id', 'user id', 'personid'], true)) { $p = $i; break; }
        }
        $end = null;
        if ($p !== null) {
            for ($i = $p; $i < $total; $i++) {
                if (strtolower($cells[$i]) === 'leave') { $end = $i; break; }
            }
        }

        if ($p !== null && $end !== null) {
            $start = ($p > 0 && preg_match('/^(no\.?|sl\.? ?no\.?|#)$/i', $cells[$p - 1])) ? $p - 1 : $p;
            $n     = $end - $start + 1;
            $grid  = [array_slice($cells, $start, $n)];
            for ($i = $end + 1; $i + $n <= $total; $i += $n) {
                if (stripos($cells[$i], 'note') === 0 || stripos($cells[$i], 'date/time') === 0) break;
                $grid[] = array_slice($cells, $i, $n);
            }
            return $grid;
        }

        // fallback: well-formed html table -> normal row parsing
        $dom = new \DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML(mb_convert_encoding($html, 'HTML-ENTITIES', 'UTF-8'));
        libxml_clear_errors();
        $grid = [];
        foreach ($dom->getElementsByTagName('tr') as $tr) {
            $row = [];
            foreach ($tr->childNodes as $td) {
                if (in_array(strtolower($td->nodeName), ['td', 'th'], true)) {
                    $row[] = trim(html_entity_decode($td->textContent, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
                }
            }
            if ($row) $grid[] = $row;
        }
        return $grid;
    }

    private function gridFromSpreadsheet(string $path): array
    {
        $sheet = IOFactory::load($path)->getActiveSheet();
        $grid  = [];
        foreach ($sheet->toArray(null, true, true, false) as $row) {
            $grid[] = array_map(fn ($c) => $c === null ? '' : (string) $c, $row);
        }
        return $grid;
    }

    private function parseDate(string $v): ?string
    {
        $v = trim($v);
        if ($v === '' || $v === '-') return null;

        if (is_numeric($v) && (float) $v > 20000) {                         // Excel serial date
            return Carbon::create(1899, 12, 30)->addDays((int) $v)->format('Y-m-d');
        }
        foreach (['Y-m-d H:i:s', 'Y-m-d', 'Y/m/d', 'd-m-Y', 'd/m/Y', 'd.m.Y', 'd-M-Y', 'm/d/Y'] as $f) {
            try {
                $d = Carbon::createFromFormat($f, $v);
                if ($d && $d->format($f) === $v) return $d->format('Y-m-d');
            } catch (\Throwable $e) {}
        }
        try { return Carbon::parse($v)->format('Y-m-d'); } catch (\Throwable $e) { return null; }
    }

    private function parseTime(string $v): ?string
    {
        $v = trim($v);
        if ($v === '' || $v === '-' ) return null;

        if (is_numeric($v) && (float) $v >= 0 && (float) $v < 1) {          // Excel time fraction
            $s = (int) round((float) $v * 86400);
            return sprintf('%02d:%02d:%02d', intdiv($s, 3600), intdiv($s % 3600, 60), $s % 60);
        }
        if (preg_match('/(\d{1,2}):(\d{2})(?::(\d{2}))?\s*(AM|PM)?/i', $v, $m)) {
            $h = (int) $m[1]; $i = (int) $m[2]; $s = (int) ($m[3] ?? 0);
            if (!empty($m[4])) {
                $pm = strtoupper($m[4]) === 'PM';
                if ($pm && $h < 12) $h += 12;
                if (!$pm && $h === 12) $h = 0;
            }
            if ($h > 23 || $i > 59 || $s > 59) return null;
            return sprintf('%02d:%02d:%02d', $h, $i, $s);
        }
        return null;
    }
}