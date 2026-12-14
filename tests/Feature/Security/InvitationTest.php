<?php

namespace Tests\Feature\Security;

use App\Enums\Role;
use App\Models\Invitation;
use App\Models\TenantUser;
use App\Models\User;
use App\Notifications\InvitationNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Tests\Concerns\BuildsTenants;
use Tests\TestCase;

class InvitationTest extends TestCase
{
    use BuildsTenants, RefreshDatabase;

    private const PASSWORD = 'SenhaDoConvite2026';

    /** Envia um convite pelo fluxo real e devolve o token em texto puro capturado do e-mail. */
    private function inviteAndCaptureToken($owner, $tenant, string $email, string $role = 'agent'): string
    {
        Notification::fake();

        $this->actingInTenant($owner->user, $tenant)
            ->post(route('app.team.invite'), ['email' => $email, 'role' => $role])
            ->assertSessionHasNoErrors();

        $token = null;
        Notification::assertSentTo(new AnonymousNotifiable, InvitationNotification::class, function ($n, $channels, $notifiable) use (&$token) {
            $url = $n->toMail($notifiable)->actionUrl;
            $token = basename(parse_url($url, PHP_URL_PATH));

            return true;
        });

        auth()->logout();

        return $token;
    }

    public function test_token_is_stored_only_as_hash(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $token = $this->inviteAndCaptureToken($owner, $tenant, 'novo@exemplo.com');

        $invitation = Invitation::withoutGlobalScopes()->firstOrFail();
        $this->assertNotSame($token, $invitation->token_hash);
        $this->assertSame(hash('sha256', $token), $invitation->token_hash);
    }

    public function test_accepting_uses_role_and_email_from_invitation_not_from_form(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $token = $this->inviteAndCaptureToken($owner, $tenant, 'novo@exemplo.com', 'agent');

        $this->post(route('invitations.accept', $token), [
            'name' => 'Novo Corretor',
            'password' => self::PASSWORD,
            'password_confirmation' => self::PASSWORD,
            'role' => 'owner',
            'email' => 'outro@exemplo.com',
            'is_super_admin' => 1,
        ])->assertRedirect(route('app.dashboard'));

        $user = User::where('email', 'novo@exemplo.com')->firstOrFail();
        $this->assertFalse($user->is_super_admin);
        $this->assertNull(User::where('email', 'outro@exemplo.com')->first());
        $this->assertSame(Role::Agent, TenantUser::withoutGlobalScopes()->where('user_id', $user->id)->firstOrFail()->role);
    }

    public function test_invitation_cannot_be_reused(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $token = $this->inviteAndCaptureToken($owner, $tenant, 'novo@exemplo.com');

        $payload = ['name' => 'Xavier Souza', 'password' => self::PASSWORD, 'password_confirmation' => self::PASSWORD];
        $this->post(route('invitations.accept', $token), $payload)->assertRedirect(route('app.dashboard'));
        auth()->logout();

        $this->get(route('invitations.show', $token))->assertNotFound();
        $this->post(route('invitations.accept', $token), $payload)->assertNotFound();
    }

    public function test_expired_or_revoked_invitation_is_not_found(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $token = $this->inviteAndCaptureToken($owner, $tenant, 'novo@exemplo.com');

        Invitation::withoutGlobalScopes()->update(['expires_at' => now()->subMinute()]);
        $this->get(route('invitations.show', $token))->assertNotFound();

        Invitation::withoutGlobalScopes()->update(['expires_at' => now()->addDay(), 'revoked_at' => now()]);
        $this->get(route('invitations.show', $token))->assertNotFound();
    }

    public function test_random_tokens_are_not_found(): void
    {
        foreach (['abc', str_repeat('a', 64), str_repeat('-', 64), '../../etc/passwd'] as $token) {
            $this->get('/convite/'.rawurlencode($token))->assertNotFound();
        }
    }

    public function test_existing_account_must_be_logged_in_as_invited_email(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $invitee = User::factory()->create(['email' => 'existente@exemplo.com']);
        $intruder = User::factory()->create();
        $token = $this->inviteAndCaptureToken($owner, $tenant, 'existente@exemplo.com');

        // Visitante é mandado para o login.
        $this->get(route('invitations.show', $token))->assertRedirect(route('login'));

        // Outra conta logada não consegue aceitar no lugar do convidado.
        $this->actingAs($intruder)->post(route('invitations.accept', $token))->assertForbidden();
        $this->assertFalse(TenantUser::withoutGlobalScopes()->where('user_id', $intruder->id)->exists());

        // O próprio convidado aceita.
        $this->actingAs($invitee)->post(route('invitations.accept', $token))->assertRedirect(route('app.dashboard'));
        $this->assertTrue(TenantUser::withoutGlobalScopes()->where('user_id', $invitee->id)->exists());
    }

    public function test_new_invitation_revokes_previous_pending_one(): void
    {
        $tenant = $this->makeTenant();
        $owner = $this->addMember($tenant, Role::Owner);
        $first = $this->inviteAndCaptureToken($owner, $tenant, 'novo@exemplo.com', 'manager');
        $this->inviteAndCaptureToken($owner, $tenant, 'novo@exemplo.com', 'agent');

        $this->get(route('invitations.show', $first))->assertNotFound();
    }
}
