<?php

namespace App\Support;

/** Texto (en español) de cada tipo de notificación; lo usan la API y el push. */
class NotificationText
{
    /** @return array{0: string, 1: string} Aviso del nuevo estado de una operación. */
    private static function operation(string $actor, string $title, string $status, ?string $reason = null): array
    {
        return match ($status) {
            'pendiente_pago' => ['Pago por confirmar', "$actor avisó que pagó «{$title}». Confírmalo cuando lo recibas."],
            'pagado' => ['Pago confirmado', "$actor confirmó tu pago de «{$title}»."],
            'preparando_entrega' => ['Preparando tu pedido', "$actor está preparando «{$title}»."],
            'en_transito' => ['Tu pedido va en camino', "$actor marcó «{$title}» como en camino."],
            'entregado' => ['Pedido entregado', "$actor marcó «{$title}» como entregado. Confirma que lo recibiste."],
            'completado' => ['Entrega confirmada', "$actor confirmó la entrega de «{$title}». Ya puedes calificar."],
            'cancelado' => ['Compra cancelada', "$actor canceló la operación de «{$title}».".($reason ? " Motivo: {$reason}" : '')],
            default => ['Operación actualizada', "$actor actualizó la operación de «{$title}»."],
        };
    }

    /** Lo que se le dice a quien reportó, según la medida tomada. */
    private static function reportOutcome(array $d): string
    {
        $who = $d['target_name'] ?? 'la cuenta reportada';

        return match ($d['action'] ?? '') {
            'advertir' => "Revisamos tu reporte y enviamos una advertencia a {$who}.",
            'sancionar' => "Revisamos tu reporte y sancionamos temporalmente a {$who}.",
            'eliminar_cuenta' => "Revisamos tu reporte y eliminamos la cuenta de {$who}.",
            'ocultar_publicacion' => 'Revisamos tu reporte y ocultamos la publicación «'.($d['listing_title'] ?? '').'».',
            'descartar' => 'Revisamos tu reporte y no encontramos incumplimiento de las normas. Gracias por avisarnos.',
            default => 'Revisamos tu reporte y tomamos las medidas necesarias. Gracias por avisarnos.',
        };
    }

    /** Resultado de una disputa, contado desde el lado de quien lo lee. */
    private static function disputeOutcome(array $d): string
    {
        $title = $d['listing_title'] ?? 'la operación';
        $buyer = ($d['role'] ?? '') === 'buyer';
        $what = match ($d['decision'] ?? '') {
            'favor_comprador' => $buyer
                ? "Moderación resolvió a tu favor: la operación de «{$title}» se canceló."
                : "Moderación resolvió a favor del comprador: la operación de «{$title}» se canceló.",
            'favor_vendedor' => $buyer
                ? "Moderación resolvió a favor del vendedor: la operación de «{$title}» se dio por completada."
                : "Moderación resolvió a tu favor: la operación de «{$title}» se dio por completada.",
            default => "Moderación cerró la disputa de «{$title}»: la operación sigue su curso normal.",
        };

        return $what.(! empty($d['reason']) ? ' Nota: '.$d['reason'] : '');
    }

    /** @return array{0: string, 1: string} [título, cuerpo] */
    public static function render(string $type, array $d): array
    {
        $actor = $d['actor_name'] ?? 'Alguien';
        $title = $d['listing_title'] ?? 'una publicación';
        $offer = isset($d['amount'])
            ? '$'.number_format((float) $d['amount'], 2).' × '.rtrim(rtrim(number_format((float) ($d['quantity'] ?? 1), 2, '.', ''), '0'), '.')
            : '';

        return match ($type) {
            'new_message' => ["Mensaje de $actor", $d['preview'] ?? ''],
            'offer_received' => ["Nueva oferta de $actor", "$offer por «{$title}»"],
            'offer_countered' => ["Contraoferta de $actor", "$offer por «{$title}»"],
            'offer_accepted' => ['Oferta aceptada', "$actor aceptó tu oferta por «{$title}»".(isset($d['operation_id']) ? ". Operación #{$d['operation_id']}." : '.')],
            'offer_rejected' => ['Oferta rechazada', "$actor rechazó tu oferta por «{$title}»."],
            'offer_cancelled' => ['Oferta cancelada', "$actor canceló su oferta por «{$title}»."],
            'listing_approved' => ['Publicación aprobada', "«{$title}» ya es visible para todos."],
            'featured_activated' => ($d['kind'] ?? '') === 'profile'
                ? ['Perfil destacado', 'Tu perfil aparece primero en las búsquedas hasta el '.($d['until_text'] ?? '').'.']
                : ['Publicación destacada', "«{$title}» sale en Destacados hasta el ".($d['until_text'] ?? '').'.'],
            'featured_rejected' => ['Destacado no activado', 'Tu solicitud de destacado no se activó. Motivo: '.($d['reason'] ?? 'sin especificar')],
            'listing_rejected' => ['Publicación rechazada', "Moderación rechazó «{$title}». Motivo: ".($d['reason'] ?? 'sin especificar')],
            'listing_suspended' => ['Publicación suspendida', "«{$title}» fue suspendida tras un reporte.".(! empty($d['reason']) ? " Nota: {$d['reason']}" : '')],
            'operation_updated' => self::operation($actor, $title, $d['status'] ?? '', $d['reason'] ?? null),
            'review_received' => ['Nueva calificación', "$actor calificó la operación de «{$title}»."],
            'account_warning' => ['Advertencia de moderación', 'Recibiste una advertencia por incumplir las normas de AgroLink. Motivo: '.($d['reason'] ?? 'sin especificar').'. Si se repite, tu cuenta puede ser sancionada.'],
            'account_suspended' => ['Cuenta sancionada', 'Tu cuenta quedó sancionada hasta el '.($d['until_text'] ?? '').'. Mientras tanto no puedes publicar, escribir ni ofertar y tus publicaciones están ocultas. Motivo: '.($d['reason'] ?? 'sin especificar')],
            'account_deleted' => ['Cuenta eliminada', 'Moderación eliminó tu cuenta por incumplir las normas de AgroLink. Motivo: '.($d['reason'] ?? 'sin especificar')],
            'report_resolved' => ['Atendimos tu reporte', self::reportOutcome($d)],
            'dispute_opened' => ['Disputa abierta', "$actor abrió una disputa por «{$title}»: ".($d['reason'] ?? 'problema con la operación').'. Da tu versión para que moderación decida.'],
            'dispute_replied' => ['Respuesta en la disputa', "$actor dio su versión en la disputa de «{$title}». Moderación ya puede decidir."],
            'dispute_resolved' => ['Disputa resuelta', self::disputeOutcome($d)],
            'verification_approved' => ['¡Felicidades, ya estás verificado!', 'Revisamos tu documentación: ya eres un usuario verificado y tus publicaciones muestran la insignia.'],
            'verification_rejected' => ['Verificación rechazada', 'No pudimos verificar tu cuenta. Motivo: '.($d['reason'] ?? 'sin especificar').'. Corrige y vuelve a enviarla.'],
            'moderator_invited' => ['Invitación a moderación', 'El dueño de AgroLink te invitó a ser moderador. Abre la app para aceptar y ver tu PIN.'],
            'mod_listing_review' => ['Urgente: publicación por revisar', "«{$title}» espera revisión para poder mostrarse."],
            'mod_report' => ['Urgente: nuevo reporte', ($d['target'] ?? 'Una cuenta').' fue reportada: '.($d['reason'] ?? 'sin motivo').'.'],
            'mod_dispute' => ['Urgente: disputa abierta', "Se abrió una disputa en la operación de «{$title}»: ".($d['reason'] ?? 'problema con la operación').'.'],
            'mod_verification' => ['Urgente: verificación por revisar', ($d['actor_name'] ?? 'Alguien').' envió sus documentos para verificar su cuenta.'],
            'mod_featured' => ['Solicitud de destacado', ($d['actor_name'] ?? 'Alguien').' pidió destacar '.(($d['kind'] ?? '') === 'profile' ? 'su perfil' : "«{$title}»").' ('.($d['days'] ?? '?').' días).'],
            default => ['Notificación', ''],
        };
    }
}
