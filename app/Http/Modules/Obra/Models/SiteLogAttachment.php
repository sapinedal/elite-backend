<?php

namespace App\Http\Modules\Obra\Models;

use Illuminate\Database\Eloquent\Model;

/** Foto o documento de un registro de la bitácora de obra. */
class SiteLogAttachment extends Model
{
    protected $fillable = ['site_log_id', 'file_path', 'name', 'mime', 'size', 'user_id'];

    protected $casts = ['size' => 'integer'];

    public function log()
    {
        return $this->belongsTo(SiteLog::class, 'site_log_id');
    }

    public function isImage(): bool
    {
        return in_array($this->mime, ['image/jpeg', 'image/png', 'image/webp'], true);
    }
}
