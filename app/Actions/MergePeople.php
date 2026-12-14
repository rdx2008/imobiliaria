<?php

namespace App\Actions;

use App\Models\Conversation;
use App\Models\Lead;
use App\Models\Person;
use App\Models\PersonConsent;
use App\Models\PersonMerge;
use App\Models\Property;
use App\Models\SecurityEvent;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Fusão de pessoas duplicadas (S-26).
 *
 * - As duas precisam ser da imobiliária atual (o escopo do tenant e o route
 *   binding garantem; aqui ainda conferimos tenant_id).
 * - Leads, conversas, imóveis e consentimentos da duplicada passam para a que
 *   fica. Campos vazios da que fica são completados; nada preenchido é sobrescrito.
 * - A duplicada é arquivada (soft delete), nunca apagada, e a fusão pode ser
 *   desfeita por 7 dias: só os registros movidos naquela fusão voltam.
 */
class MergePeople
{
    /** Campos copiados da duplicada quando a que fica está vazia. */
    private const FILL = ['email', 'phone', 'birth_date', 'source'];

    /** @return array<string, int> quantos registros de cada tipo serão movidos */
    public function preview(Person $keeper, Person $merged): array
    {
        return [
            'leads' => Lead::withTrashed()->where('person_id', $merged->id)->count(),
            'conversations' => Conversation::where('person_id', $merged->id)->count(),
            'properties' => Property::withTrashed()->where('owner_person_id', $merged->id)->count(),
            'consents' => PersonConsent::where('person_id', $merged->id)->count(),
        ];
    }

    public function merge(Person $keeper, Person $merged, int $actorUserId): PersonMerge
    {
        if ($keeper->is($merged) || $keeper->tenant_id !== $merged->tenant_id) {
            throw ValidationException::withMessages(['other' => 'Escolha duas pessoas diferentes da mesma imobiliária.']);
        }

        return DB::transaction(function () use ($keeper, $merged, $actorUserId) {
            // Trava as duas linhas na mesma ordem para não haver fusão cruzada em paralelo.
            $locked = Person::whereKey([$keeper->id, $merged->id])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $keeper = $locked->get($keeper->id);
            $merged = $locked->get($merged->id);

            if (! $keeper || ! $merged) {
                throw ValidationException::withMessages(['other' => 'Uma das pessoas já foi excluída ou unida a outra.']);
            }

            $moved = [
                'leads' => Lead::withTrashed()->where('person_id', $merged->id)->pluck('id')->all(),
                'conversations' => Conversation::where('person_id', $merged->id)->pluck('id')->all(),
                'properties' => Property::withTrashed()->where('owner_person_id', $merged->id)->pluck('id')->all(),
                'consents' => PersonConsent::where('person_id', $merged->id)->pluck('id')->all(),
            ];

            // Updates direto na consulta: o consentimento é imutável pelo modelo, mas
            // trocar o titular duplicado pelo correto não altera a prova registrada.
            Lead::withTrashed()->whereKey($moved['leads'])->update(['person_id' => $keeper->id]);
            Conversation::whereKey($moved['conversations'])->update(['person_id' => $keeper->id]);
            Property::withTrashed()->whereKey($moved['properties'])->update(['owner_person_id' => $keeper->id]);
            PersonConsent::whereKey($moved['consents'])->update(['person_id' => $keeper->id]);

            $snapshot = [
                'merged_phone' => $merged->phone,
                'keeper_before' => [],
                'keeper_kind' => $keeper->kind,
                'keeper_notes' => $keeper->notes,
            ];

            // O telefone é único por imobiliária: libera na duplicada antes de passar.
            $mergedPhone = $merged->phone;
            $merged->phone = null;
            $merged->save();

            foreach (self::FILL as $field) {
                $value = $field === 'phone' ? $mergedPhone : $merged->{$field};

                if (blank($keeper->{$field}) && filled($value)) {
                    $snapshot['keeper_before'][$field] = null;
                    $keeper->{$field} = $value;
                }
            }

            if (blank($keeper->document) && filled($merged->document)) {
                $snapshot['keeper_before']['document'] = null;
                $keeper->document = $merged->document;
                $keeper->document_last4 = $merged->document_last4;
            }

            $keeper->kind = array_values(array_unique([...($keeper->kind ?? []), ...($merged->kind ?? [])]));

            if (filled($merged->notes)) {
                $keeper->notes = Str::limit(trim(($keeper->notes ? $keeper->notes."\n\n" : '').'Da ficha unida de '.$merged->name.': '.$merged->notes), 5000, '');
            }

            $keeper->save();
            $merged->delete();

            $merge = new PersonMerge;
            $merge->keeper_id = $keeper->id;
            $merge->merged_id = $merged->id;
            $merge->moved = $moved;
            $merge->snapshot = $snapshot;
            $merge->merged_by_user_id = $actorUserId;
            $merge->save();

            SecurityEvent::record('person.merged', null, [
                'merge' => $merge->uuid, 'keeper' => $keeper->uuid, 'merged' => $merged->uuid,
                'moved' => array_map('count', $moved),
            ]);

            return $merge;
        });
    }

    public function undo(PersonMerge $merge, int $actorUserId): void
    {
        DB::transaction(function () use ($merge, $actorUserId) {
            $merge = PersonMerge::whereKey($merge->id)->lockForUpdate()->firstOrFail();

            if (! $merge->canUndo()) {
                throw ValidationException::withMessages(['merge' => 'Esta fusão não pode mais ser desfeita (prazo de '.PersonMerge::UNDO_DAYS.' dias ou já desfeita).']);
            }

            $keeper = Person::withTrashed()->whereKey($merge->keeper_id)->lockForUpdate()->first();
            $merged = Person::withTrashed()->whereKey($merge->merged_id)->lockForUpdate()->first();

            if (! $keeper || ! $merged || $keeper->trashed() || ! $merged->trashed()) {
                throw ValidationException::withMessages(['merge' => 'As fichas mudaram depois da fusão (uma foi excluída ou restaurada). Desfaça manualmente.']);
            }

            $snapshot = $merge->snapshot ?? [];
            $moved = $merge->moved ?? [];

            // Volta só o que foi movido nesta fusão e ainda está com a ficha que ficou.
            Lead::withTrashed()->whereKey($moved['leads'] ?? [])->where('person_id', $keeper->id)->update(['person_id' => $merged->id]);
            Conversation::whereKey($moved['conversations'] ?? [])->where('person_id', $keeper->id)->update(['person_id' => $merged->id]);
            Property::withTrashed()->whereKey($moved['properties'] ?? [])->where('owner_person_id', $keeper->id)->update(['owner_person_id' => $merged->id]);
            PersonConsent::whereKey($moved['consents'] ?? [])->where('person_id', $keeper->id)->update(['person_id' => $merged->id]);

            foreach (array_keys($snapshot['keeper_before'] ?? []) as $field) {
                $keeper->{$field} = null;

                if ($field === 'document') {
                    $keeper->document_last4 = null;
                }
            }

            $keeper->kind = $snapshot['keeper_kind'] ?? $keeper->kind;
            $keeper->notes = $snapshot['keeper_notes'] ?? null;
            $keeper->save();

            $merged->restore();
            $phone = $snapshot['merged_phone'] ?? null;

            // Devolve o telefone só se ninguém mais o usa.
            if ($phone && ! Person::withTrashed()->where('phone', $phone)->whereKeyNot($merged->id)->exists()) {
                $merged->phone = $phone;
                $merged->save();
            }

            $merge->undone_at = now();
            $merge->undone_by_user_id = $actorUserId;
            $merge->snapshot = null; // nada pessoal fica guardado depois de desfeita
            $merge->save();

            SecurityEvent::record('person.merge_undone', null, ['merge' => $merge->uuid, 'keeper' => $keeper->uuid, 'merged' => $merged->uuid]);
        });
    }

    /**
     * Pares prováveis: mesmo e-mail ou mesmo nome (sem acento e caixa).
     *
     * @return list<array{0: Person, 1: Person, 2: string}>
     */
    public function candidates(int $limit = 50): array
    {
        $people = Person::orderBy('id')->get(['id', 'uuid', 'tenant_id', 'name', 'email', 'phone', 'document_last4', 'kind', 'created_at']);
        $pairs = [];
        $seen = [];

        foreach (['email' => 'mesmo e-mail', 'name' => 'mesmo nome'] as $field => $reason) {
            $groups = $people->filter(fn (Person $p) => filled($p->{$field}))
                ->groupBy(fn (Person $p) => Str::lower(Str::ascii(preg_replace('/\s+/', ' ', trim((string) $p->{$field})))));

            foreach ($groups as $group) {
                $group = $group->values();

                for ($i = 0; $i < $group->count() - 1 && count($pairs) < $limit; $i++) {
                    for ($j = $i + 1; $j < $group->count() && count($pairs) < $limit; $j++) {
                        $key = $group[$i]->id.'-'.$group[$j]->id;

                        if (! isset($seen[$key])) {
                            $seen[$key] = true;
                            $pairs[] = [$group[$i], $group[$j], $reason];
                        }
                    }
                }
            }
        }

        return $pairs;
    }
}
