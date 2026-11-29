<?php

namespace Tests\Feature;

use Tests\ApiTestCase;

class ModerationAlertsTest extends ApiTestCase
{
    public function test_moderadores_reciben_aviso_urgente_de_reportes_y_publicaciones_en_revision(): void
    {
        $mod = $this->makeUser('moderador', twoFactor: true);
        $user = $this->makeUser();
        $other = $this->makeUser();

        $this->as($user)->postJson("/api/users/{$other->id}/report", [
            'reason' => 'fraude',
            'description' => 'Me pidió un depósito y nunca entregó.',
        ])->assertCreated();
        $this->assertDatabaseHas('notificaciones', ['notificable_id' => $mod->id, 'tipo' => 'mod_report']);
        // A quien reporta no le llega el aviso de moderación.
        $this->assertDatabaseMissing('notificaciones', ['notificable_id' => $user->id, 'tipo' => 'mod_report']);

        $listing = $this->makeListing($user);
        $listing->update(['estatus' => 'en_revision']);
        $this->assertDatabaseHas('notificaciones', ['notificable_id' => $mod->id, 'tipo' => 'mod_listing_review']);
    }
}
