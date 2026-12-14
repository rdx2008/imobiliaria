<?php

namespace App\Models;

use App\Enums\LeadStatus;
use App\Enums\Role;
use App\Support\Tenancy\BelongsToTenant;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Str;

/**
 * Lead. Nada é preenchível em massa: responsável, etapa, situação e pessoa só
 * mudam pelas actions do CRM, que gravam o evento correspondente na linha do tempo.
 * Corretor só enxerga leads atribuídos a ele (scopeVisibleTo, S-21).
 */
class Lead extends Model
{
    use BelongsToTenant, SoftDeletes;

    protected $fillable = [];

    public const TEMPERATURES = ['cold' => 'Frio', 'warm' => 'Morno', 'hot' => 'Quente'];

    protected function casts(): array
    {
        return [
            'status' => LeadStatus::class,
            'qualification' => 'array',
            'assigned_at' => 'datetime',
            'first_response_due_at' => 'datetime',
            'first_responded_at' => 'datetime',
            'stage_changed_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'won_at' => 'datetime',
            'lost_at' => 'datetime',
            'ai_handled' => 'boolean',
        ];
    }

    protected static function booted(): void
    {
        static::creating(fn (Lead $lead) => $lead->uuid ??= (string) Str::uuid());
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function scopeVisibleTo(Builder $query, TenantUser $actor): Builder
    {
        if ($actor->hasRole(Role::Owner, Role::Manager)) {
            return $query;
        }

        if ($actor->hasRole(Role::Agent)) {
            return $query->where('assigned_user_id', $actor->user_id);
        }

        return $query->whereRaw('1 = 0');
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }

    public function pipeline(): BelongsTo
    {
        return $this->belongsTo(Pipeline::class);
    }

    public function stage(): BelongsTo
    {
        return $this->belongsTo(PipelineStage::class, 'stage_id');
    }

    public function source(): BelongsTo
    {
        return $this->belongsTo(LeadSource::class, 'source_id');
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function assignee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_user_id');
    }

    public function lostReason(): BelongsTo
    {
        return $this->belongsTo(LostReason::class);
    }

    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    public function events(): HasMany
    {
        return $this->hasMany(LeadEvent::class)->latest('created_at')->latest('id');
    }

    public function visits(): HasMany
    {
        return $this->hasMany(Visit::class)->orderBy('scheduled_at');
    }

    public function proposals(): HasMany
    {
        return $this->hasMany(Proposal::class)->latest('id');
    }

    public function tasks(): HasMany
    {
        return $this->hasMany(Task::class)->orderBy('done_at')->orderBy('due_at');
    }

    public function temperatureLabel(): string
    {
        return self::TEMPERATURES[$this->temperature] ?? $this->temperature;
    }

    public function isOverdueForFirstResponse(): bool
    {
        return $this->first_responded_at === null
            && $this->first_response_due_at !== null
            && $this->first_response_due_at->isPast()
            && $this->status->isOpen();
    }
}
