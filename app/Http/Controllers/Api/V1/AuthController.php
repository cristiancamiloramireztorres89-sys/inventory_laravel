<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Api\BaseApiController;
use App\Http\Resources\Api\V1\UsuarioResource;
use App\Models\Usuario;
use App\Services\ImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use App\Mail\CodigoRecuperacionMail;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;

class AuthController extends BaseApiController
{
    /**
     * Autenticación de usuarios para la app móvil de Flutter.
     * Retorna el token de acceso Bearer y los datos del usuario.
     */
    public function login(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'correo' => ['required', 'email'],
            'contrasena' => ['required', 'string'],
            'device_name' => ['nullable', 'string', 'max:100'],
        ], [
            'correo.required' => 'El correo electrónico es obligatorio.',
            'correo.email' => 'El correo debe tener un formato válido.',
            'contrasena.required' => 'La contraseña es obligatoria.',
        ]);

        if ($validator->fails()) {
            return $this->sendError('Errores de validación', $validator->errors()->toArray(), 422);
        }

        $usuario = Usuario::with('rol')->where('correo', $request->correo)->first();

        if (! $usuario || ! Hash::check($request->contrasena, $usuario->contrasena)) {
            return $this->sendError('Las credenciales proporcionadas son incorrectas.', [], 401);
        }

        if (! $usuario->estaActivo()) {
            return $this->sendError('Esta cuenta se encuentra inactiva. Contacte al administrador.', [], 403);
        }

        $deviceName = $request->input('device_name', 'flutter-mobile');
        $token = $usuario->createToken($deviceName)->plainTextToken;

        return $this->sendResponse([
            'token' => $token,
            'token_type' => 'Bearer',
            'usuario' => new UsuarioResource($usuario),
        ], 'Inicio de sesión exitoso.');
    }

    /**
     * Cerrar sesión y revocar el token actual desde Flutter.
     */
    public function logout(Request $request): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();
        if ($usuario && $usuario->currentAccessToken()) {
            $usuario->currentAccessToken()->delete();
        }

        return $this->sendResponse(null, 'Sesión cerrada exitosamente en este dispositivo.');
    }

    /**
     * Obtener los datos del perfil del usuario autenticado.
     */
    public function perfil(Request $request): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user()->load('rol');

        return $this->sendResponse(new UsuarioResource($usuario), 'Perfil recuperado con éxito.');
    }

    /**
     * Listar todos los usuarios para la administración en Flutter.
     */
    public function usuarios(): JsonResponse
    {
        $usuarios = Usuario::with('rol')->orderBy('id_usuario', 'asc')->get();

        return $this->sendResponse(UsuarioResource::collection($usuarios), 'Usuarios recuperados con éxito.');
    }

    /**
     * Registrar un nuevo usuario desde Flutter.
     */
    public function crearUsuario(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'nombre' => ['required', 'string', 'max:150'],
            'correo' => ['required', 'email', 'unique:usuarios,correo'],
            'contrasena' => ['required', 'string', 'min:6'],
            'id_rol' => ['required', 'integer'],
            'telefono' => ['nullable', 'string', 'max:30'],
        ]);

        if ($validator->fails()) {
            return $this->sendError('Errores de validación', $validator->errors()->toArray(), 422);
        }

        $usuario = Usuario::create([
            'nombre' => $request->nombre,
            'correo' => $request->correo,
            'contrasena' => $request->contrasena,
            'id_rol' => (int) $request->id_rol,
            'telefono' => $request->telefono,
            'activo' => true,
        ]);

        $usuario->load('rol');

        return $this->sendResponse(new UsuarioResource($usuario), 'Usuario creado exitosamente.');
    }

    /**
     * Actualizar usuario desde Flutter.
     */
    public function actualizarUsuario(Request $request, $id): JsonResponse
    {
        $usuario = Usuario::find($id);
        if (! $usuario) {
            return $this->sendError('Usuario no encontrado', [], 404);
        }

        $validator = Validator::make($request->all(), [
            'nombre' => ['required', 'string', 'max:150'],
            'correo' => ['required', 'email', 'unique:usuarios,correo,' . $usuario->id_usuario . ',id_usuario'],
            'id_rol' => ['required', 'integer'],
            'contrasena' => ['nullable', 'string', 'min:6'],
            'telefono' => ['nullable', 'string', 'max:30'],
        ]);

        if ($validator->fails()) {
            return $this->sendError('Errores de validación', $validator->errors()->toArray(), 422);
        }

        $data = [
            'nombre' => $request->nombre,
            'correo' => $request->correo,
            'id_rol' => (int) $request->id_rol,
        ];

        if ($request->filled('telefono')) {
            $data['telefono'] = $request->telefono;
        }

        if ($request->filled('contrasena')) {
            $data['contrasena'] = $request->contrasena;
        }

        $usuario->update($data);
        $usuario->load('rol');

        return $this->sendResponse(new UsuarioResource($usuario), 'Usuario actualizado exitosamente.');
    }

    /**
     * Alternar estado activo / inactivo de un usuario desde Flutter.
     */
    public function toggleUsuario($id): JsonResponse
    {
        $usuario = Usuario::find($id);
        if (! $usuario) {
            return $this->sendError('Usuario no encontrado', [], 404);
        }

        $currentId = auth('sanctum')->id() ?? auth()->id() ?? Auth::id();
        if ($currentId && (int)$usuario->id_usuario === (int)$currentId) {
            return $this->sendError('No puedes desactivar tu propia cuenta en sesión activa.', [], 400);
        }

        $usuario->activo = ! (bool) $usuario->activo;
        $usuario->save();
        $usuario->load('rol');

        $mensaje = $usuario->activo
            ? "Usuario '{$usuario->nombre}' activado exitosamente."
            : "Usuario '{$usuario->nombre}' desactivado exitosamente.";

        return $this->sendResponse(new UsuarioResource($usuario), $mensaje);
    }

    /**
     * Eliminar usuario desde Flutter.
     */
    public function eliminarUsuario($id): JsonResponse
    {
        $usuario = Usuario::find($id);
        if (! $usuario) {
            return $this->sendError('Usuario no encontrado', [], 404);
        }

        $currentId = auth('sanctum')->id() ?? auth()->id() ?? Auth::id();
        if ($currentId && (int)$usuario->id_usuario === (int)$currentId) {
            return $this->sendError('No puedes eliminar tu propia cuenta en sesión activa.', [], 400);
        }

        if ($usuario->ventas()->exists() || $usuario->compras()->exists()) {
            return $this->sendError("El usuario '{$usuario->nombre}' tiene registros en compras o ventas. Desactiva su cuenta en lugar de eliminarlo.", [], 400);
        }

        $nombre = $usuario->nombre;
        $usuario->delete();

        return $this->sendResponse([], "Usuario '$nombre' eliminado exitosamente.");
    }

    /**
     * Paso 1 Recuperación: Enviar código OTP de 6 dígitos al correo del usuario.
     */
    public function enviarCodigoRecuperacion(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'correo' => ['required', 'string', 'email'],
        ], [
            'correo.required' => 'Debes ingresar tu correo electrónico.',
            'correo.email'    => 'Ingresa un formato de correo electrónico válido.',
        ]);

        if ($validator->fails()) {
            return $this->sendError('Errores de validación', $validator->errors()->toArray(), 422);
        }

        $correo = strtolower(trim($request->input('correo')));
        $usuario = Usuario::where('correo', $correo)->first();

        if (! $usuario) {
            return $this->sendError('El correo electrónico ingresado no se encuentra registrado en el sistema.', [], 404);
        }

        if (! $usuario->estaActivo()) {
            return $this->sendError('Esta cuenta de usuario ha sido desactivada. Comunícate con el administrador.', [], 403);
        }

        $codigo = (string) random_int(100000, 999999);

        DB::table('password_reset_tokens')->updateOrInsert(
            ['email' => $correo],
            [
                'token'      => Hash::make($codigo),
                'created_at' => now(),
            ]
        );

        try {
            Mail::to($correo)->send(new CodigoRecuperacionMail($codigo, $usuario->nombre));
        } catch (\Throwable $e) {
            Log::warning("Error al enviar código de recuperación API a {$correo}: " . $e->getMessage());
            return $this->sendError('No se pudo enviar el correo de verificación en este momento. Intenta más tarde.', [], 500);
        }

        return $this->sendResponse(
            ['correo' => $correo],
            "Hemos enviado un código de seguridad de 6 dígitos a {$correo}."
        );
    }

    /**
     * Paso 2 Recuperación: Verificar que el código de 6 dígitos sea válido y no haya expirado.
     */
    public function verificarCodigoRecuperacion(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'correo' => ['required', 'string', 'email'],
            'codigo' => ['required', 'string', 'size:6'],
        ], [
            'correo.required' => 'El correo es obligatorio.',
            'codigo.required' => 'Debes ingresar el código de 6 dígitos.',
            'codigo.size'     => 'El código debe contener exactamente 6 dígitos.',
        ]);

        if ($validator->fails()) {
            return $this->sendError('Errores de validación', $validator->errors()->toArray(), 422);
        }

        $correo = strtolower(trim($request->input('correo')));
        $codigo = trim($request->input('codigo'));

        $registro = DB::table('password_reset_tokens')->where('email', $correo)->first();

        if (! $registro) {
            return $this->sendError('No hay ninguna solicitud de recuperación activa para este correo.', [], 404);
        }

        if ($registro->created_at && Carbon::parse($registro->created_at)->addMinutes(15)->isPast()) {
            return $this->sendError('El código de seguridad ha expirado (validez de 15 minutos). Solicita uno nuevo.', [], 410);
        }

        if (! Hash::check($codigo, $registro->token)) {
            return $this->sendError('El código de verificación ingresado es incorrecto.', [], 422);
        }

        return $this->sendResponse(
            ['correo' => $correo, 'verificado' => true],
            '¡Código verificado con éxito! Ahora define tu nueva contraseña.'
        );
    }

    /**
     * Paso 3 Recuperación: Actualizar la contraseña con el código verificado.
     */
    public function restablecerContrasena(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'correo'     => ['required', 'string', 'email'],
            'codigo'     => ['required', 'string', 'size:6'],
            'contrasena' => ['required', 'string', 'min:6', 'confirmed'],
        ], [
            'correo.required'      => 'El correo es obligatorio.',
            'codigo.required'      => 'El código de verificación es obligatorio.',
            'codigo.size'          => 'El código debe tener 6 dígitos.',
            'contrasena.required'  => 'Debes ingresar una nueva contraseña.',
            'contrasena.min'       => 'La nueva contraseña debe tener al menos 6 caracteres.',
            'contrasena.confirmed' => 'La confirmación de la contraseña no coincide.',
        ]);

        if ($validator->fails()) {
            return $this->sendError('Errores de validación', $validator->errors()->toArray(), 422);
        }

        $correo = strtolower(trim($request->input('correo')));
        $codigo = trim($request->input('codigo'));

        $registro = DB::table('password_reset_tokens')->where('email', $correo)->first();

        if (! $registro) {
            return $this->sendError('No hay una solicitud de recuperación activa para este correo.', [], 404);
        }

        if ($registro->created_at && Carbon::parse($registro->created_at)->addMinutes(15)->isPast()) {
            return $this->sendError('El código de seguridad ha expirado. Solicita uno nuevo.', [], 410);
        }

        if (! Hash::check($codigo, $registro->token)) {
            return $this->sendError('Código de verificación inválido.', [], 422);
        }

        $usuario = Usuario::where('correo', $correo)->first();
        if (! $usuario) {
            return $this->sendError('Usuario no encontrado.', [], 404);
        }

        $usuario->contrasena = Hash::make($request->input('contrasena'));
        $usuario->save();

        DB::table('password_reset_tokens')->where('email', $correo)->delete();

        return $this->sendResponse(
            [],
            '¡Tu contraseña ha sido restablecida exitosamente! Ya puedes iniciar sesión.'
        );
    }

    /**
     * Actualizar perfil y foto del usuario autenticado desde Flutter.
     */
    public function actualizarPerfil(Request $request): JsonResponse
    {
        /** @var Usuario $usuario */
        $usuario = $request->user();

        $validator = Validator::make($request->all(), [
            'nombre' => ['nullable', 'string', 'max:150'],
            'telefono' => ['nullable', 'string', 'max:30'],
        ]);

        if ($validator->fails()) {
            return $this->sendError('Errores de validación', $validator->errors()->toArray(), 422);
        }

        $data = [];
        if ($request->filled('nombre')) {
            $data['nombre'] = trim($request->input('nombre'));
        }
        if ($request->has('telefono')) {
            $data['telefono'] = $request->input('telefono') ? trim((string) $request->input('telefono')) : null;
        }

        if ($request->hasFile('foto')) {
            $data['foto'] = ImageService::processToBase64($request->file('foto'), 400, 400, 82);
        } elseif ($request->filled('foto') && str_starts_with((string) $request->input('foto'), 'data:image/')) {
            $data['foto'] = $request->input('foto');
        }

        if (! empty($data)) {
            $usuario->update($data);
        }

        $usuario->load('rol');

        return $this->sendResponse(
            new UsuarioResource($usuario),
            'Perfil actualizado exitosamente.'
        );
    }
}