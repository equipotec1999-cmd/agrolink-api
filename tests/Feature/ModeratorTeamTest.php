<?php

namespace Tests\Feature;

use App\Models\User;
use Tests\ApiTestCase;

class ModeratorTeamTest extends ApiTestCase
{
    private function owner(): User
    {
        $u = $this->makeUser('moderador', twoFactor: true);
        $u->forceFill(['correo' => 'ramirez12354cr@gmail.com'])->save();

        return $u->fresh();
    }

    public function test_solo_la_duena_ve_la_lista(): void
    {
        $owner = $this->owner();
        $this->as($owner)->getJson('/api/me')->assertJsonPath('data.is_owner', true);
        $this->getJson('/api/team/moderators')->assertOk()->assertJsonFragment(['email' => 'ramirez12354cr@gmail.com']);

        $otherMod = $this->makeUser('moderador', twoFactor: true);
        $this->as($otherMod)->getJson('/api/me')->assertJsonPath('data.is_owner', false);
        $this->getJson('/api/team/moderators')->assertForbidden();
        $this->as($this->makeUser())->getJson('/api/team/moderators')->assertForbidden();
    }

    public function test_el_dueno_invita_la_persona_acepta_y_dicta_su_pin(): void
    {
        $owner = $this->owner();
        $candidate = $this->makeUser();

        // Sin invitación nadie puede generar un PIN.
        $this->as($candidate)->getJson('/api/me/moderator-invitation')->assertJsonPath('data.invited', false);
        $this->postJson('/api/me/moderator-invitation/accept')->assertNotFound();
        $this->postJson('/api/me/moderator-invite-code')->assertNotFound();

        $this->as($owner)->postJson('/api/team/moderators/invite', ['email' => strtoupper($candidate->correo)])->assertCreated();
        $this->assertDatabaseHas('notificaciones', ['notificable_id' => $candidate->id, 'tipo' => 'moderator_invited']);
        $this->getJson('/api/team/moderators')->assertJsonPath('invitations.0.accepted', false);

        // Antes de aceptar no se le puede agregar.
        $this->postJson('/api/team/moderators', ['email' => $candidate->correo, 'code' => '123456'])->assertUnprocessable();

        $this->as($candidate)->getJson('/api/me/moderator-invitation')->assertJsonPath('data.invited', true);
        $code = $this->postJson('/api/me/moderator-invitation/accept')->assertOk()->json('code');
        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);

        $wrong = $code === '000000' ? '111111' : '000000';
        $this->as($owner)->getJson('/api/team/moderators')->assertJsonPath('invitations.0.accepted', true);
        $this->postJson('/api/team/moderators', ['email' => $candidate->correo, 'code' => $wrong])->assertUnprocessable();
        $this->postJson('/api/team/moderators', ['email' => $candidate->correo, 'code' => $code])->assertCreated();

        $this->assertTrue($candidate->fresh()->hasRole('moderador'));
        $this->postJson('/api/team/moderators', ['email' => $candidate->correo, 'code' => $code])->assertUnprocessable();
    }

    public function test_rechazar_invitacion_y_solo_el_dueno_invita(): void
    {
        $owner = $this->owner();
        $candidate = $this->makeUser();

        $this->as($this->makeUser('moderador', twoFactor: true))
            ->postJson('/api/team/moderators/invite', ['email' => $candidate->correo])->assertForbidden();
        $this->as($owner)->postJson('/api/team/moderators/invite', ['email' => 'nadie@ejemplo.com'])->assertUnprocessable();

        $this->postJson('/api/team/moderators/invite', ['email' => $candidate->correo])->assertCreated();
        $this->as($candidate)->deleteJson('/api/me/moderator-invitation')->assertOk();
        $this->getJson('/api/me/moderator-invitation')->assertJsonPath('data.invited', false);
        $this->postJson('/api/me/moderator-invitation/accept')->assertNotFound();
        $this->assertFalse($candidate->fresh()->hasRole('moderador'));
    }

    public function test_quitar_moderador_pero_no_a_la_duena(): void
    {
        $owner = $this->owner();
        $mod = $this->makeUser('moderador', twoFactor: true);

        $this->as($owner)->deleteJson("/api/team/moderators/{$mod->id}")->assertOk();
        $this->assertFalse($mod->fresh()->hasRole('moderador'));
        $this->deleteJson("/api/team/moderators/{$owner->id}")->assertUnprocessable();
    }
}
