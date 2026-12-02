<?php

namespace Tests\Feature;

use App\Models\Offer;
use App\Models\Operation;
use Tests\ApiTestCase;

class StatsDashboardTest extends ApiTestCase
{
    public function test_tablero_de_estadisticas_cuenta_ventas_completadas_por_mes(): void
    {
        $seller = $this->makeUser();
        $buyer = $this->makeUser();
        $listing = $this->makeListing($seller);

        $conv = $this->as($buyer)->postJson("/api/listings/{$listing->id}/conversation")->json('data.id');
        $this->postJson("/api/conversations/$conv/offers", ['amount' => 1000, 'quantity' => 1])->assertCreated();
        $this->as($seller)->postJson('/api/offers/'.Offer::firstOrFail()->id.'/accept')->assertOk();

        // Aún en proceso: no suma ingresos.
        $this->getJson('/api/me/dashboard?months=6')
            ->assertOk()
            ->assertJsonPath('data.summary.sales_completed', 0)
            ->assertJsonPath('data.sales_status.in_progress', 1)
            ->assertJsonCount(6, 'data.monthly');

        $op = Operation::firstOrFail();
        $op->update(['estatus' => 'completado', 'entregado_en' => now()]);
        $monto = (float) $op->monto;

        $res = $this->getJson('/api/me/dashboard?months=6')->assertOk();
        $res->assertJsonPath('data.summary.sales_completed', 1)
            ->assertJsonPath('data.summary.conversations_received', 1)
            ->assertJsonPath('data.monthly.5.sales', 1)
            ->assertJsonPath('data.top_listings.0.id', (string) $listing->id)
            ->assertJsonCount(1, 'data.by_category');
        $this->assertEquals($monto, $res->json('data.summary.revenue_total'));
        $this->assertEquals($monto, $res->json('data.summary.revenue_this_month'));
        $this->assertEquals(100.0, $res->json('data.summary.conversion'));

        // Al comprador le cuenta como compra.
        $this->as($buyer)->getJson('/api/me/dashboard')
            ->assertJsonPath('data.summary.purchases_completed', 1)
            ->assertJsonPath('data.summary.sales_completed', 0);
    }
}
