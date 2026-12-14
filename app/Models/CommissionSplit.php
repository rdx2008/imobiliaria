<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CommissionSplit extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const ROLES = ['vendedor' => 'Vendedor', 'captador' => 'Captador', 'gestor' => 'Gestor', 'parceiro' => 'Parceiro externo', 'imobiliaria' => 'Imobiliária'];

    /** Papéis que precisam apontar para alguém da equipe. */
    public const NEEDS_USER = ['vendedor', 'captador', 'gestor'];

    protected function casts(): array
    {
        return ['percent' => 'decimal:2'];
    }

    public function deal(): BelongsTo
    {
        return $this->belongsTo(Deal::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function roleLabel(): string
    {
        return self::ROLES[$this->role] ?? $this->role;
    }
}
