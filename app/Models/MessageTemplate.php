<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Template de mensagem do WhatsApp. Fora da janela de 24 h só template aprovado pela Meta.
 * O corpo usa {{1}}, {{2}}... como na Meta.
 */
class MessageTemplate extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const CATEGORIES = ['utility' => 'Utilidade', 'marketing' => 'Marketing'];

    public const STATUSES = ['pending' => 'Em análise', 'approved' => 'Aprovado', 'rejected' => 'Rejeitado'];

    protected static function booted(): void
    {
        static::creating(fn (MessageTemplate $t) => $t->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    /** @param  list<string>  $values */
    public function render(array $values): string
    {
        return preg_replace_callback('/\{\{(\d+)\}\}/', fn ($m) => $values[(int) $m[1] - 1] ?? '', $this->body);
    }
}
