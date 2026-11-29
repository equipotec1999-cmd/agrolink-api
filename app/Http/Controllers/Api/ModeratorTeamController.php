<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\NotificationService;
use Carbon\Carbon;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Equipo de moderación. Ver, invitar, agregar y quitar moderadores es exclusivo de la cuenta
 * dueña (config agrolink.owner_email). Flujo:
 *  1. El dueño invita con el correo de la persona (POST /team/moderators/invite).
 *  2. A la persona le sale el aviso en pantalla; al aceptar ve un PIN de 6 dígitos.
 *  3. El dueño escribe ese PIN (POST /team/moderators) y la persona queda como moderadora.
 * Nadie puede pedir unirse por su cuenta: sin invitación no hay PIN.
 */
class ModeratorTeamController extends Controller
{
    private const CODE_MINUTES = 10;
    private const MAX_ATTEMPTS = 5;
    private const INVITE_DAYS = 7;

    private function owner(Request $request): User
    {
        $user = $request->user();
        abort_unless($user->isOwner(), 403, 'Solo el dueño de AgroLink administra moderadores.');

        return $user;
    }

    private function audit(Request $request, string $action, User $target): void
    {
        AuditLog::create([
            'usuario_id' => $request->user()->id,
            'accion' => $action,
            'auditable_tipo' => 'user',
            'auditable_id' => $target->id,
            'cambios' => ['correo' => $target->correo],
            'direccion_ip' => $request->ip(),
            'agente_usuario' => Str::limit((string) $request->userAgent(), 250, ''),
        ]);
    }

    /** Lista de moderadores y administradores. */
    public function index(Request $request)
    {
        $owner = $this->owner($request);
        $team = User::role(['moderador', 'administrador'])
            ->whereNull('eliminado_en')
            ->orderBy('nombre')
            ->get()
            ->map(fn (User $u) => [
                'id' => $u->id,
                'name' => trim($u->nombre.' '.($u->apellidos ?? '')),
                'email' => $u->correo,
                'roles' => $u->getRoleNames()->values(),
                'two_factor_enabled' => $u->hasTwoFactorEnabled(),
                'is_owner' => $u->id === $owner->id,
            ])
            ->values();

        $invites = DB::table('invitaciones_moderador')
            ->join('usuarios', 'usuarios.id', '=', 'invitaciones_moderador.usuario_id')
            ->whereNotNull('invitaciones_moderador.invitado_en')
            ->where('invitaciones_moderador.invitacion_expira_en', '>', Carbon::now())
            ->orderByDesc('invitaciones_moderador.invitado_en')
            ->get(['usuarios.id', 'usuarios.nombre', 'usuarios.apellidos', 'usuarios.correo', 'invitaciones_moderador.codigo_hash', 'invitaciones_moderador.expira_en'])
            ->map(fn ($r) => [
                'id' => $r->id,
                'name' => trim($r->nombre.' '.($r->apellidos ?? '')),
                'email' => $r->correo,
                // accepted = ya aceptó y tiene un PIN vigente en su pantalla.
                'accepted' => $r->codigo_hash !== null && $r->expira_en !== null && Carbon::parse($r->expira_en)->isFuture(),
            ])
            ->values();

        return response()->json(['data' => $team, 'invitations' => $invites]);
    }

    /** El dueño invita a una cuenta por su correo; a esa persona le sale el aviso en pantalla. */
    public function invite(Request $request)
    {
        $owner = $this->owner($request);
        $data = $request->validate(['email' => ['required', 'email']]);

        $target = User::whereRaw('lower(correo) = ?', [strtolower(trim($data['email']))])
            ->whereNull('eliminado_en')
            ->first();
        if (! $target) {
            throw ValidationException::withMessages(['email' => ['No hay ninguna cuenta de AgroLink con ese correo.']]);
        }
        abort_if($target->id === $owner->id, 422, 'Ya eres parte del equipo.');
        abort_if($target->hasAnyRole(['moderador', 'administrador']), 422, 'Esa cuenta ya es parte del equipo de moderación.');

        DB::table('invitaciones_moderador')->updateOrInsert(
            ['usuario_id' => $target->id],
            [
                'codigo_hash' => null,
                'intentos' => 0,
                'expira_en' => null,
                'invitado_en' => Carbon::now(),
                'invitacion_expira_en' => Carbon::now()->addDays(self::INVITE_DAYS),
                'creado_en' => Carbon::now(),
            ],
        );
        NotificationService::moderatorInvited($target->id);
        $this->audit($request, 'moderator.invited', $target);

        return response()->json(['message' => "Le llegó la invitación a {$target->nombre}. Cuando la acepte, te dirá su PIN."], 201);
    }

    private function pendingFor(User $user): ?object
    {
        $row = DB::table('invitaciones_moderador')->where('usuario_id', $user->id)->first();
        if (! $row || ! $row->invitado_en || ! $row->invitacion_expira_en || Carbon::parse($row->invitacion_expira_en)->isPast()) {
            return null;
        }

        return $row;
    }

    /** GET /me/moderator-invitation: ¿me invitaron? (la app muestra el aviso si es así). */
    public function pending(Request $request)
    {
        $user = $request->user();
        $row = $user->hasAnyRole(['moderador', 'administrador']) ? null : $this->pendingFor($user);

        return response()->json(['data' => [
            'invited' => $row !== null,
            'accepted' => $row !== null && $row->codigo_hash !== null,
        ]]);
    }

    /** Acepta la invitación y genera el PIN de 6 dígitos que se le dicta al dueño. */
    public function accept(Request $request)
    {
        $user = $request->user();
        abort_if($user->hasAnyRole(['moderador', 'administrador']), 422, 'Ya eres parte del equipo de moderación.');
        $row = $this->pendingFor($user);
        abort_unless($row, 404, 'No tienes una invitación a moderación. Solo el dueño de AgroLink puede invitarte.');

        $code = str_pad((string) random_int(0, 999_999), 6, '0', STR_PAD_LEFT);
        DB::table('invitaciones_moderador')->where('id', $row->id)->update([
            'codigo_hash' => Hash::make($code),
            'intentos' => 0,
            'expira_en' => Carbon::now()->addMinutes(self::CODE_MINUTES),
        ]);

        return response()->json([
            'code' => $code,
            'email' => $user->correo,
            'expires_in_minutes' => self::CODE_MINUTES,
        ]);
    }

    /** Rechaza la invitación. */
    public function decline(Request $request)
    {
        DB::table('invitaciones_moderador')->where('usuario_id', $request->user()->id)->delete();

        return response()->json(['message' => 'Rechazaste la invitación.']);
    }

    /** La dueña agrega a alguien con su correo y el código de su pantalla. */
    public function store(Request $request)
    {
        $this->owner($request);
        $data = $request->validate([
            'email' => ['required', 'email'],
            'code' => ['required', 'string', 'size:6'],
        ]);

        $target = User::whereRaw('lower(correo) = ?', [strtolower(trim($data['email']))])
            ->whereNull('eliminado_en')
            ->first();
        $row = $target ? DB::table('invitaciones_moderador')->where('usuario_id', $target->id)->first() : null;

        if (! $row || ! $row->codigo_hash || ! $row->expira_en) {
            throw ValidationException::withMessages(['code' => ['Esa persona todavía no acepta la invitación. Cuando la acepte le saldrá su PIN.']]);
        }
        if (Carbon::parse($row->expira_en)->isPast() || $row->intentos >= self::MAX_ATTEMPTS) {
            DB::table('invitaciones_moderador')->where('id', $row->id)->update(['codigo_hash' => null, 'expira_en' => null, 'intentos' => 0]);
            throw ValidationException::withMessages(['code' => ['El PIN venció. Pídele que vuelva a abrir la invitación para generar otro.']]);
        }
        if (! Hash::check($data['code'], $row->codigo_hash)) {
            DB::table('invitaciones_moderador')->where('id', $row->id)->increment('intentos');
            throw ValidationException::withMessages(['code' => ['Código incorrecto.']]);
        }

        DB::table('invitaciones_moderador')->where('id', $row->id)->delete();
        $target->assignRole('moderador');
        $this->audit($request, 'moderator.added', $target);

        return response()->json(['message' => "{$target->nombre} ya es moderador."], 201);
    }

    /** Quita el rol de moderación (la dueña no puede quitarse a sí misma). */
    public function destroy(Request $request, User $user)
    {
        $owner = $this->owner($request);
        abort_if($user->id === $owner->id, 422, 'No puedes quitarte a ti misma del equipo.');
        abort_unless($user->hasAnyRole(['moderador', 'administrador']), 404);

        $user->removeRole('moderador');
        if ($user->hasRole('administrador')) {
            $user->removeRole('administrador');
        }
        // Cierra sus sesiones: al volver a entrar ya no ve moderación.
        $user->tokens()->delete();
        $this->audit($request, 'moderator.removed', $user);

        return response()->json(['message' => 'Se quitó del equipo de moderación.']);
    }
}
