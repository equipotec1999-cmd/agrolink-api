<?php

namespace App\Observers;

use App\Models\Dispute;
use App\Models\FeaturedRequest;
use App\Models\Listing;
use App\Models\Report;
use App\Models\User;
use App\Models\VerificationRequest;
use App\Services\NotificationService;
use Throwable;

/**
 * Avisos urgentes al equipo de moderación cuando hay algo que revisar: una publicación que
 * entra a revisión, un reporte, una disputa, una verificación o una solicitud de destacado.
 * Se engancha a los eventos de los modelos, así cubre todos los caminos que los crean.
 */
class ModerationAlerts
{
    public static function register(): void
    {
        $toReview = function (Listing $l): void {
            if ($l->estatus === 'en_revision' && ($l->wasRecentlyCreated || $l->wasChanged('estatus'))) {
                NotificationService::toModerators('mod_listing_review', [
                    'listing_id' => (string) $l->id,
                    'listing_title' => $l->titulo,
                ], $l->usuario_id);
            }
        };
        Listing::created($toReview);
        Listing::updated($toReview);

        Report::created(function (Report $r): void {
            try {
                $target = $r->reportable_tipo === 'listing'
                    ? '«'.(Listing::find($r->reportable_id)?->titulo ?? 'una publicación').'»'
                    : (User::find($r->reportable_id)?->nombre ?? 'Una cuenta');
            } catch (Throwable) {
                $target = null;
            }
            NotificationService::toModerators('mod_report', [
                'report_id' => (string) $r->id,
                'target' => $target,
                'reason' => str_replace('_', ' ', (string) $r->motivo),
            ], $r->reportante_id);
        });

        Dispute::created(function (Dispute $d): void {
            $title = null;
            try {
                $title = $d->operation?->listing?->titulo;
            } catch (Throwable) {
            }
            NotificationService::toModerators('mod_dispute', [
                'operation_id' => $d->operacion_id,
                'listing_title' => $title,
                'reason' => Dispute::MOTIVOS[$d->motivo] ?? $d->motivo,
            ], $d->abierta_por_id);
        });

        VerificationRequest::created(function (VerificationRequest $v): void {
            NotificationService::toModerators('mod_verification', [
                'actor_name' => User::find($v->usuario_id)?->nombre,
            ], $v->usuario_id);
        });

        FeaturedRequest::created(function (FeaturedRequest $f): void {
            NotificationService::toModerators('mod_featured', [
                'actor_name' => User::find($f->usuario_id)?->nombre,
                'kind' => $f->tipo === 'perfil' ? 'profile' : 'listing',
                'listing_title' => $f->publicacion_id ? Listing::find($f->publicacion_id)?->titulo : null,
                'days' => $f->dias,
            ], $f->usuario_id);
        });
    }
}
