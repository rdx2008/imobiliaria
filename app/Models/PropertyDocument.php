<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/** Documento do imóvel (matrícula, IPTU...). O arquivo fica cifrado; ver DocumentVault. */
class PropertyDocument extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    protected $hidden = ['path', 'sha256'];

    public const TYPES = ['matricula' => 'Matrícula', 'iptu' => 'IPTU', 'planta' => 'Planta', 'laudo' => 'Laudo', 'outro' => 'Outro'];

    /** Conteúdo real aceito => extensão usada no download. */
    public const MIMES = ['application/pdf' => 'pdf', 'image/jpeg' => 'jpg', 'image/png' => 'png'];

    public const MAX_PER_PROPERTY = 30;

    protected function casts(): array
    {
        return ['expires_at' => 'date'];
    }

    protected static function booted(): void
    {
        static::creating(fn (PropertyDocument $d) => $d->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function uploadedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }

    public function typeLabel(): string
    {
        return self::TYPES[$this->type] ?? $this->type;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }
}
