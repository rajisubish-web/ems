<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;

class TicketAttachment extends Model
{
    use HasFactory;

    protected $fillable = [
        'ticket_id',
        'ticket_comment_id',
        'uploaded_by',
        'original_name',
        'path',
        'size',
    ];

    public function ticket()
    {
        return $this->belongsTo(Ticket::class);
    }

    public function comment()
    {
        return $this->belongsTo(TicketComment::class, 'ticket_comment_id');
    }

    public function uploader()
    {
        return $this->belongsTo(User::class, 'uploaded_by');
    }

    /**
     * Public URL of the file.
     * Base URL comes from config/filesystems.php -> disks.public.url
     * (or FILES_URL in .env), so it is defined in ONE place only.
     * Also handles older rows whose path was a full URL or began with "public/".
     */
    public function getUrlAttribute(): string
    {
        $path = ltrim((string) $this->path, '/');

        // legacy rows that stored a full URL
        if (preg_match('#^https?://#i', $path)) {
            return $path;
        }

        // legacy rows saved as "public/tickets/..."
        $path = preg_replace('#^public/#', '', $path);

        return Storage::disk('public')->url($path);
    }
}