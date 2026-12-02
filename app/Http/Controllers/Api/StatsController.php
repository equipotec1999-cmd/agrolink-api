<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Listing;
use App\Models\Operation;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Estadísticas del usuario para el tablero de su perfil: ventas e ingresos por mes, compras,
 * ventas por categoría, estado de sus operaciones y sus publicaciones con mejor desempeño.
 * Una venta cuenta (y suma ingresos) cuando la operación quedó completada; el mes es el de la entrega.
 */
class StatsController extends Controller
{
    private const DONE = ['completado', 'confirmado'];

    public function dashboard(Request $request)
    {
        $user = $request->user();
        $months = max(3, min(24, (int) $request->query('months', 12)));
        $start = Carbon::now()->startOfMonth()->subMonths($months - 1);
        $cols = ['id', 'publicacion_id', 'monto', 'estatus', 'entregado_en', 'actualizado_en', 'creado_en'];

        $sales = Operation::where('vendedor_id', $user->id)->get($cols);
        $buys = Operation::where('comprador_id', $user->id)->get($cols);
        $isDone = fn ($o) => in_array($o->estatus, self::DONE, true);
        $monthOf = fn ($o) => Carbon::parse($o->entregado_en ?? $o->actualizado_en ?? $o->creado_en)->format('Y-m');

        $doneSales = $sales->filter($isDone)->values();
        $doneBuys = $buys->filter($isDone)->values();

        // Meses en cero para que la gráfica no tenga huecos.
        $monthly = [];
        for ($i = 0; $i < $months; $i++) {
            $key = $start->copy()->addMonths($i)->format('Y-m');
            $monthly[$key] = ['month' => $key, 'sales' => 0, 'revenue' => 0.0, 'purchases' => 0, 'spent' => 0.0];
        }
        foreach ($doneSales as $o) {
            $k = $monthOf($o);
            if (isset($monthly[$k])) {
                $monthly[$k]['sales']++;
                $monthly[$k]['revenue'] += (float) $o->monto;
            }
        }
        foreach ($doneBuys as $o) {
            $k = $monthOf($o);
            if (isset($monthly[$k])) {
                $monthly[$k]['purchases']++;
                $monthly[$k]['spent'] += (float) $o->monto;
            }
        }
        $monthly = array_map(fn ($m) => [...$m, 'revenue' => round($m['revenue'], 2), 'spent' => round($m['spent'], 2)], array_values($monthly));

        $revenue = round((float) $doneSales->sum('monto'), 2);
        $thisMonth = Carbon::now()->format('Y-m');
        $lastMonth = Carbon::now()->subMonthNoOverflow()->format('Y-m');
        $revenueIn = fn (string $k) => round((float) $doneSales->filter(fn ($o) => $monthOf($o) === $k)->sum('monto'), 2);

        $listings = Listing::where('usuario_id', $user->id)->get(['id', 'titulo', 'estatus']);
        $listingIds = $listings->pluck('id');
        $favorites = $listingIds->isEmpty() ? collect() : DB::table('favoritos')
            ->whereIn('publicacion_id', $listingIds)
            ->selectRaw('publicacion_id, count(*) as n')->groupBy('publicacion_id')->pluck('n', 'publicacion_id');
        $conversations = DB::table('conversaciones')->where('vendedor_id', $user->id)
            ->selectRaw('publicacion_id, count(*) as n')->groupBy('publicacion_id')->pluck('n', 'publicacion_id');
        $conversationsTotal = (int) $conversations->sum();

        $reviews = DB::table('resenas')->where('evaluado_id', $user->id)
            ->get(['exactitud', 'cumplimiento', 'comunicacion', 'pago', 'recepcion']);
        $scores = $reviews->map(function ($r) {
            $vals = array_filter([$r->exactitud, $r->cumplimiento, $r->comunicacion, $r->pago, $r->recepcion], fn ($v) => $v !== null);

            return $vals ? array_sum($vals) / count($vals) : null;
        })->filter(fn ($v) => $v !== null);

        return response()->json(['data' => [
            'months' => $months,
            'summary' => [
                'revenue_total' => $revenue,
                'revenue_this_month' => $revenueIn($thisMonth),
                'revenue_last_month' => $revenueIn($lastMonth),
                'sales_completed' => $doneSales->count(),
                'avg_ticket' => $doneSales->count() ? round($revenue / $doneSales->count(), 2) : 0,
                'purchases_completed' => $doneBuys->count(),
                'spent_total' => round((float) $doneBuys->sum('monto'), 2),
                'listings_active' => $listings->where('estatus', 'publicada')->count(),
                'listings_total' => $listings->count(),
                'favorites_received' => (int) $favorites->sum(),
                'conversations_received' => $conversationsTotal,
                // De cada 100 conversaciones que te abren, cuántas terminan en venta completada.
                'conversion' => $conversationsTotal ? round($doneSales->count() / $conversationsTotal * 100, 1) : null,
                'rating' => $scores->isEmpty() ? null : round($scores->avg(), 1),
                'reviews_count' => $reviews->count(),
            ],
            'monthly' => $monthly,
            'sales_status' => [
                'completed' => $doneSales->count(),
                'in_progress' => $sales->filter(fn ($o) => ! in_array($o->estatus, [...self::DONE, 'cancelado', 'disputa'], true))->count(),
                'disputed' => $sales->where('estatus', 'disputa')->count(),
                'cancelled' => $sales->where('estatus', 'cancelado')->count(),
            ],
            'by_category' => $this->byCategory($doneSales),
            'top_listings' => $this->topListings($listings, $doneSales, $favorites, $conversations),
        ]]);
    }

    private function byCategory(Collection $doneSales): array
    {
        if ($doneSales->isEmpty()) {
            return [];
        }
        $cats = DB::table('publicaciones as p')
            ->join('tipos_producto as t', 't.id', '=', 'p.tipo_producto_id')
            ->join('categorias as c', 'c.id', '=', 't.categoria_id')
            ->whereIn('p.id', $doneSales->pluck('publicacion_id')->unique())
            ->get(['p.id', 'c.slug', 'c.nombre'])
            ->keyBy('id');

        return $doneSales
            ->groupBy(fn ($o) => $cats[$o->publicacion_id]->slug ?? 'otros')
            ->map(fn ($ops, $slug) => [
                'slug' => $slug,
                'name' => $cats->firstWhere('slug', $slug)->nombre ?? 'Otros',
                'sales' => $ops->count(),
                'revenue' => round((float) $ops->sum('monto'), 2),
            ])
            ->sortByDesc('revenue')
            ->values()
            ->all();
    }

    private function topListings(Collection $listings, Collection $doneSales, Collection $favorites, Collection $conversations): array
    {
        $bySale = $doneSales->groupBy('publicacion_id');

        return $listings
            ->map(fn ($l) => [
                'id' => (string) $l->id,
                'title' => $l->titulo,
                'status' => $l->estatus,
                'sales' => isset($bySale[$l->id]) ? $bySale[$l->id]->count() : 0,
                'revenue' => isset($bySale[$l->id]) ? round((float) $bySale[$l->id]->sum('monto'), 2) : 0,
                'favorites' => (int) ($favorites[$l->id] ?? 0),
                'conversations' => (int) ($conversations[$l->id] ?? 0),
            ])
            ->filter(fn ($r) => $r['sales'] + $r['favorites'] + $r['conversations'] > 0)
            ->sortBy([['revenue', 'desc'], ['conversations', 'desc'], ['favorites', 'desc']])
            ->take(5)
            ->values()
            ->all();
    }
}
