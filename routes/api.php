<?php

use App\Http\Controllers\Api\AccountController;
use App\Http\Controllers\Api\AuthController;
use App\Http\Controllers\Api\CatalogController;
use App\Http\Controllers\Api\ComplianceRuleController;
use App\Http\Controllers\Api\ConversationController;
use App\Http\Controllers\Api\SavedSearchController;
use App\Http\Controllers\Api\DeviceController;
use App\Http\Controllers\Api\FavoriteController;
use App\Http\Controllers\Api\ListingController;
use App\Http\Controllers\Api\MarketController;
use App\Http\Controllers\Api\DisputeController;
use App\Http\Controllers\Api\LegalController;
use App\Http\Controllers\Api\ModerationController;
use App\Http\Controllers\Api\NotificationController;
use App\Http\Controllers\Api\OfferController;
use App\Http\Controllers\Api\OperationController;
use App\Http\Controllers\Api\ReviewController;
use App\Http\Controllers\Api\ReportController;
use App\Http\Controllers\Api\TwoFactorController;
use App\Http\Controllers\Api\VerificationController;
use App\Http\Controllers\Api\VerificationReviewController;
use Illuminate\Support\Facades\Route;

// Auth (Fase 1 §21: rate limiting en login/registro contra fuerza bruta).
Route::post('/register', [AuthController::class, 'register'])->middleware('throttle:6,1');
Route::post('/login', [AuthController::class, 'login'])->middleware('throttle:6,1');
Route::post('/verify-contact', [AuthController::class, 'verifyContact'])->middleware('throttle:10,1');
Route::post('/resend-verification', [AuthController::class, 'resendVerification'])->middleware('throttle:3,1');
Route::post('/forgot-password', [AuthController::class, 'forgotPassword'])->middleware('throttle:5,1');
Route::post('/reset-password', [AuthController::class, 'resetPassword'])->middleware('throttle:5,1');

Route::middleware(['auth:sanctum', 'full.session'])->group(function () {
    Route::post('/logout', [AuthController::class, 'logout']);
    Route::get('/me', [AuthController::class, 'me']);
    Route::get('/me/stats', [AccountController::class, 'stats']);
    Route::get('/me/dashboard', [\App\Http\Controllers\Api\StatsController::class, 'dashboard']);
    Route::patch('/me', [AccountController::class, 'update']);
    Route::post('/me/password', [AccountController::class, 'password'])->middleware('throttle:6,1');
    Route::post('/me/avatar', [AccountController::class, 'avatar'])->middleware('throttle:12,1');
    Route::delete('/me/avatar', [AccountController::class, 'deleteAvatar']);
    Route::post('/me/accept-terms', [LegalController::class, 'accept']);
    Route::post('/me/delete', [AccountController::class, 'destroy'])->middleware('throttle:5,1');
});

// Verificación en dos pasos, paso 2 del login: SOLO acepta el token pendiente.
Route::post('/two-factor/challenge', [TwoFactorController::class, 'challenge'])
    ->middleware(['auth:sanctum', 'ability:two-factor-pending', 'throttle:6,1']);

// Aviso de privacidad y términos: públicos (se leen antes de crear la cuenta).
Route::get('/legal/{doc}', [LegalController::class, 'show'])->whereIn('doc', ['privacidad', 'terminos']);

// Catálogo: lectura pública, no requiere sesión (se necesita para poder buscar sin cuenta).
Route::get('/categories', [CatalogController::class, 'categories']);
Route::get('/product-types/{productType}/attributes', [CatalogController::class, 'productTypeAttributes']);

// Estadísticas de mercado: agregados públicos leídos de la constelación.
Route::get('/market/summary', [MarketController::class, 'summary'])->middleware('throttle:30,1');
Route::get('/market/prices', [MarketController::class, 'prices'])->middleware('throttle:30,1');

// Listings: lectura pública; escritura requiere sesión.
Route::get('/listings', [ListingController::class, 'index']);
// «Destacados de la semana»: pagados vigentes + 4 gratis por mérito que rotan cada 2 días.
Route::get('/listings/weekly', [ListingController::class, 'weekly'])->middleware('throttle:60,1');
Route::get('/listings/{listing}', [ListingController::class, 'show']);
Route::get('/listings/{listing}/recommended', [ListingController::class, 'recommended'])->middleware('throttle:60,1');
// Perfil público de un usuario (sus publicaciones salen de /listings?seller_id=).
Route::get('/users/{user}/public', [\App\Http\Controllers\Api\PublicProfileController::class, 'show'])
    ->whereNumber('user')->middleware('throttle:60,1');
// Buscar perfiles por nombre y precio de destacar (públicos).
Route::get('/users/search', [\App\Http\Controllers\Api\UserSearchController::class, 'index'])->middleware('throttle:60,1');
Route::get('/featured/pricing', [\App\Http\Controllers\Api\FeaturedController::class, 'pricing']);
// Archivo de un documento: enlace firmado y temporal que solo reciben el dueño y moderación.
Route::get('/listing-documents/{document}/file', [ListingController::class, 'documentFile'])
    ->middleware('signed:relative')
    ->name('listing-documents.file');

Route::middleware(['auth:sanctum', 'full.session'])->group(function () {
    Route::get('/my/listings', [ListingController::class, 'mine']);
    // Destacados pagados (apagados hasta FEATURED_SALES_ENABLED=true).
    Route::post('/featured/requests', [\App\Http\Controllers\Api\FeaturedController::class, 'store'])->middleware('throttle:10,1');
    Route::get('/my/featured-requests', [\App\Http\Controllers\Api\FeaturedController::class, 'mine']);
    Route::post('/featured/requests/{featuredRequest}/cancel', [\App\Http\Controllers\Api\FeaturedController::class, 'cancel']);
    Route::post('/listings', [ListingController::class, 'store']);
    Route::patch('/listings/{listing}', [ListingController::class, 'update']);
    Route::delete('/listings/{listing}', [ListingController::class, 'destroy']);
    Route::post('/listings/{listing}/publish', [ListingController::class, 'publish']);
    Route::post('/listings/{listing}/resubmit', [ListingController::class, 'resubmit']);
    Route::post('/listings/{listing}/archive', [ListingController::class, 'archive']);
    Route::post('/listings/{listing}/media', [ListingController::class, 'uploadMedia']);
    Route::delete('/listings/{listing}/media/{media}', [ListingController::class, 'destroyMedia']);
    Route::post('/listings/{listing}/media/order', [ListingController::class, 'reorderMedia']);
    Route::post('/listings/{listing}/documents', [ListingController::class, 'storeDocument'])->middleware('throttle:20,1');
    Route::delete('/listings/{listing}/documents/{document}', [ListingController::class, 'destroyDocument']);

    // Búsquedas guardadas.
    Route::get('/saved-searches', [SavedSearchController::class, 'index']);
    Route::post('/saved-searches', [SavedSearchController::class, 'store']);
    Route::delete('/saved-searches/{search}', [SavedSearchController::class, 'destroy']);

    // Favoritos (Fase 4). PUT/DELETE son idempotentes a propósito: la app los
    // reintenta sin riesgo si la red falla a medias.
    Route::get('/favorites', [FavoriteController::class, 'index']);
    Route::get('/favorites/ids', [FavoriteController::class, 'ids']);
    Route::put('/favorites/{listing}', [FavoriteController::class, 'store']);
    Route::delete('/favorites/{listing}', [FavoriteController::class, 'destroy']);

    // Chat (Fase 5). Mensajes por polling (`after_id`); sin WebSockets por ahora.
    Route::get('/conversations', [ConversationController::class, 'index']);
    Route::post('/listings/{listing}/conversation', [ConversationController::class, 'start']);
    Route::delete('/conversations/{conversation}', [ConversationController::class, 'destroy']);
    Route::get('/conversations/{conversation}/messages', [ConversationController::class, 'messages']);
    Route::post('/conversations/{conversation}/messages', [ConversationController::class, 'send'])
        ->middleware('throttle:60,1');
    Route::post('/conversations/{conversation}/location', [ConversationController::class, 'sendLocation'])
        ->middleware('throttle:20,1');

    // Ofertas (Fase 5, bloque 2). Una oferta es un mensaje especial de la conversación.
    Route::post('/conversations/{conversation}/offers', [OfferController::class, 'store'])->middleware('throttle:30,1');
    Route::post('/offers/{offer}/accept', [OfferController::class, 'accept']);
    Route::post('/offers/{offer}/reject', [OfferController::class, 'reject']);
    Route::post('/offers/{offer}/cancel', [OfferController::class, 'cancel']);

    // Operaciones (Fase 5, bloque 3): lectura. Los cambios de estado llegan con pagos/entrega.
    Route::get('/operations', [OperationController::class, 'index']);
    Route::get('/operations/{operation}', [OperationController::class, 'show']);
    Route::post('/operations/{operation}/transition', [OperationController::class, 'transition']);
    Route::post('/operations/{operation}/deliver', [OperationController::class, 'deliver'])->middleware('throttle:10,1');
    Route::post('/operations/{operation}/pin', [OperationController::class, 'regeneratePin'])->middleware('throttle:6,1');
    Route::post('/operations/{operation}/review', [ReviewController::class, 'store']);
    Route::post('/operations/{operation}/dispute', [DisputeController::class, 'store'])->middleware('throttle:6,1');
    Route::post('/operations/{operation}/dispute/reply', [DisputeController::class, 'reply'])->middleware('throttle:6,1');
    Route::get('/sellers/{user}/reviews', [ReviewController::class, 'forSeller']);

    // Notificaciones dentro de la app (Fase 5, bloque 4).
    Route::get('/notifications', [NotificationController::class, 'index']);
    Route::post('/notifications/read-all', [NotificationController::class, 'readAll']);
    Route::post('/notifications/{id}/read', [NotificationController::class, 'read'])
        ->whereUuid('id');

    // Push (Fase 5, bloque 5): token FCM del celular.
    Route::post('/devices', [DeviceController::class, 'store']);
    Route::post('/devices/unregister', [DeviceController::class, 'destroy']);

    // Moderación (Fase 6). Reportar: cualquier usuario con sesión.
    Route::post('/listings/{listing}/report', [ReportController::class, 'store'])->middleware('throttle:10,1');
    Route::post('/users/{user}/report', [ReportController::class, 'storeUser'])->middleware('throttle:10,1');

    // Verificación de vendedor (quien la pide).
    Route::get('/verification', [VerificationController::class, 'show']);
    Route::post('/verification', [VerificationController::class, 'store'])->middleware('throttle:5,60');
    Route::post('/verification/congrats-seen', [VerificationController::class, 'congratsSeen']);

    // Solo con permiso (no por nombre de rol).
    Route::prefix('moderation')->middleware('two-factor')->group(function () {
        Route::middleware('can:moderate listings')->group(function () {
            Route::get('/listings', [ModerationController::class, 'listings']);
            Route::post('/listings/{listing}/approve', [ModerationController::class, 'approve']);
            Route::post('/listings/{listing}/reject', [ModerationController::class, 'reject']);
            Route::post('/listings/{listing}/suspend', [ModerationController::class, 'suspend']);
            Route::delete('/listings/{listing}', [ModerationController::class, 'destroy'])->withTrashed();
            // Destacados: publicaciones, perfiles y solicitudes pagadas.
            Route::post('/listings/{listing}/feature', [\App\Http\Controllers\Api\FeaturedModerationController::class, 'featureListing']);
            Route::delete('/listings/{listing}/feature', [\App\Http\Controllers\Api\FeaturedModerationController::class, 'unfeatureListing']);
            Route::post('/users/{user}/feature', [\App\Http\Controllers\Api\FeaturedModerationController::class, 'featureUser']);
            Route::delete('/users/{user}/feature', [\App\Http\Controllers\Api\FeaturedModerationController::class, 'unfeatureUser']);
            Route::get('/featured-requests', [\App\Http\Controllers\Api\FeaturedModerationController::class, 'requests']);
            Route::post('/featured-requests/{featuredRequest}/activate', [\App\Http\Controllers\Api\FeaturedModerationController::class, 'activate']);
            Route::post('/featured-requests/{featuredRequest}/reject', [\App\Http\Controllers\Api\FeaturedModerationController::class, 'reject']);
        });
        Route::middleware('can:moderate documents')->group(function () {
            Route::get('/verifications', [VerificationReviewController::class, 'index']);
            Route::get('/verifications/{verification}/documents/{document}', [VerificationReviewController::class, 'document']);
            Route::post('/verifications/{verification}/approve', [VerificationReviewController::class, 'approve']);
            Route::post('/verifications/{verification}/reject', [VerificationReviewController::class, 'reject']);
        });
        Route::middleware('can:resolve reports')->group(function () {
            Route::get('/reports', [ModerationController::class, 'reports']);
            Route::post('/reports/{report}/resolve', [ModerationController::class, 'resolveReport']);
            Route::get('/reports/{report}/thread', [ModerationController::class, 'reportThread']);
            Route::get('/disputes', [DisputeController::class, 'index']);
            Route::post('/mail-test', [ModerationController::class, 'mailTest'])->middleware('throttle:5,1');
            Route::post('/disputes/{dispute}/resolve', [DisputeController::class, 'resolve']);
        });
    });

    // Equipo de moderación: solo la cuenta dueña lo administra (se valida en el controlador).
    Route::get('/me/moderator-invitation', [\App\Http\Controllers\Api\ModeratorTeamController::class, 'pending']);
    Route::post('/me/moderator-invitation/accept', [\App\Http\Controllers\Api\ModeratorTeamController::class, 'accept'])->middleware('throttle:6,1');
    Route::delete('/me/moderator-invitation', [\App\Http\Controllers\Api\ModeratorTeamController::class, 'decline']);
    // Versiones viejas de la app: generar el código ahora exige haber sido invitado.
    Route::post('/me/moderator-invite-code', [\App\Http\Controllers\Api\ModeratorTeamController::class, 'accept'])->middleware('throttle:6,1');
    Route::prefix('team')->middleware('two-factor')->group(function () {
        Route::get('/moderators', [\App\Http\Controllers\Api\ModeratorTeamController::class, 'index']);
        Route::post('/moderators', [\App\Http\Controllers\Api\ModeratorTeamController::class, 'store'])->middleware('throttle:10,1');
        Route::post('/moderators/invite', [\App\Http\Controllers\Api\ModeratorTeamController::class, 'invite'])->middleware('throttle:10,1');
        Route::delete('/moderators/{user}', [\App\Http\Controllers\Api\ModeratorTeamController::class, 'destroy']);
    });

    // Administración (permiso + verificación en dos pasos, siempre).
    Route::prefix('admin')->middleware(['two-factor', 'can:manage compliance rules'])->group(function () {
        Route::get('/compliance-rules', [ComplianceRuleController::class, 'index']);
        Route::post('/compliance-rules', [ComplianceRuleController::class, 'store']);
        Route::patch('/compliance-rules/{rule}', [ComplianceRuleController::class, 'update']);
        Route::delete('/compliance-rules/{rule}', [ComplianceRuleController::class, 'destroy']);
    });

    // Activar/desactivar la verificación en dos pasos (sesión completa).
    Route::post('/two-factor/setup', [TwoFactorController::class, 'setup'])->middleware('throttle:10,1');
    Route::post('/two-factor/confirm', [TwoFactorController::class, 'confirm'])->middleware('throttle:10,1');
    Route::post('/two-factor/disable', [TwoFactorController::class, 'disable'])->middleware('throttle:6,1');
});
