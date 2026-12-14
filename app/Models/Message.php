<?php

namespace App\Models;

use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Mensagem de uma conversa. O corpo é sempre tratado como texto (escapado na tela).
 */
class Message extends Model
{
    use BelongsToTenant;

    protected $fillable = [];

    public const TYPE_LABELS = [
        'image' => '[imagem]', 'audio' => '[áudio]', 'video' => '[vídeo]', 'document' => '[documento]',
        'sticker' => '[figurinha]', 'location' => '[localização]', 'contacts' => '[contato]',
    ];

    protected function casts(): array
    {
        return [
            'error' => 'array',
            'sent_at' => 'datetime',
        ];
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function sender(): BelongsTo
    {
        return $this->belongsTo(User::class, 'sender_user_id');
    }

    public function senderLabel(): string
    {
        return match ($this->sender_type) {
            'contact' => 'Contato',
            'ai' => 'IA',
            'system' => 'Sistema',
            default => $this->sender?->name ?? 'Equipe',
        };
    }
}
