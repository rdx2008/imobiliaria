<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * Número de WhatsApp da imobiliária na Cloud API da Meta (S-40: o número é da
 * imobiliária, não do corretor). O token fica criptografado e nunca sai na tela (S-37).
 */
class WhatsappNumber extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    protected $hidden = ['access_token', 'webhook_verify_token'];

    protected function casts(): array
    {
        return [
            'access_token' => 'encrypted',
            'is_default' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (WhatsappNumber $n) {
            $n->uuid ??= (string) Str::uuid();
            $n->webhook_verify_token ??= Str::random(40);
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function hasToken(): bool
    {
        return filled($this->access_token);
    }
}
