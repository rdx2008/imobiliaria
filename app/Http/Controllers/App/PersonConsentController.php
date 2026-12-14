<?php

namespace App\Http\Controllers\App;

use App\Enums\ConsentPurpose;
use App\Http\Controllers\Controller;
use App\Models\Person;
use App\Models\PersonConsent;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * Consentimentos LGPD. Cada registro guarda a prova (quem registrou, canal,
 * IP, texto apresentado). Revogar não apaga: marca revoked_at.
 */
class PersonConsentController extends Controller
{
    public const CHANNELS = [
        'presencial' => 'Presencial',
        'whatsapp' => 'WhatsApp',
        'telefone' => 'Telefone',
        'email' => 'E-mail',
        'site' => 'Formulário do site',
        'contrato' => 'Cláusula em contrato',
    ];

    public function store(Request $request, Person $person): RedirectResponse
    {
        Gate::authorize('manageConsents', $person);

        $data = $request->validate([
            'purpose' => ['required', Rule::enum(ConsentPurpose::class)],
            'channel' => ['required', Rule::in(array_keys(self::CHANNELS))],
            'note' => ['nullable', 'string', 'max:300'],
        ]);

        $purpose = ConsentPurpose::from($data['purpose']);

        $alreadyActive = $person->consents()->where('purpose', $purpose->value)->whereNull('revoked_at')->exists();

        if ($alreadyActive) {
            return back()->withErrors(['purpose' => 'Já existe um consentimento ativo para esta finalidade.']);
        }

        $this->grant($person, $purpose, $data['channel'], $request, $data['note'] ?? null);

        return back()->with('status', 'Consentimento registrado.');
    }

    public function revoke(Request $request, Person $person, PersonConsent $consent): RedirectResponse
    {
        Gate::authorize('manageConsents', $person);

        abort_unless($consent->isActive(), 422, 'Este consentimento já foi revogado.');

        $consent->revoked_at = now();
        $consent->revoked_by_user_id = $request->user()->id;
        $consent->save();

        return back()->with('status', 'Consentimento revogado. A pessoa não será mais contatada para esta finalidade.');
    }

    /** Usado também pelo cadastro de pessoa. */
    public function grant(Person $person, ConsentPurpose $purpose, string $channel, Request $request, ?string $note = null): PersonConsent
    {
        $consent = new PersonConsent;
        $consent->person_id = $person->id;
        $consent->purpose = $purpose;
        $consent->channel = $channel;
        $consent->granted_at = now();
        $consent->recorded_by_user_id = $request->user()->id;
        $consent->evidence = [
            'ip' => $request->ip(),
            'user_agent' => mb_substr((string) $request->userAgent(), 0, 200),
            'text' => 'Autorizo '.$purpose->label().' conforme a política de privacidade da imobiliária.',
            'note' => $note,
        ];
        $consent->save();

        return $consent;
    }
}
