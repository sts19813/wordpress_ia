<?php

namespace App\Support;

use App\Models\WordPressSite;

class PublicationErrorMessage
{
    public static function describe(?string $error, ?WordPressSite $destination = null): string
    {
        $error = trim((string) $error);

        if ($error === '') {
            return 'El destino no confirmó la publicación. Intenta nuevamente.';
        }

        $message = mb_strtolower($error);

        return match (true) {
            str_contains($message, 'only photo or video can be accepted'),
            str_contains($message, 'no se pudo recuperar el contenido multimedia') => 'Instagram no pudo descargar la imagen. Verifica que el archivo sea una imagen válida e intenta nuevamente.',
            str_contains($message, 'instagram no pudo procesar el medio'),
            str_contains($message, 'video no pudo procesarse') => 'Instagram no pudo procesar el archivo. Revisa que el video sea MP4 o que la imagen sea válida e intenta nuevamente.',
            str_contains($message, 'instagram requiere una imagen') => 'Instagram necesita al menos una imagen o un video disponible para publicar.',
            str_contains($message, 'media id is not available'),
            str_contains($message, 'no está listo para publicar') => 'La red social aún está procesando el archivo. Espera un momento y vuelve a intentarlo.',
            str_contains($message, 'invalid oauth'),
            str_contains($message, 'access token'),
            str_contains($message, 'token has expired') => 'La conexión con la red social venció. Reconecta el perfil y vuelve a intentarlo.',
            str_contains($message, 'permission'),
            str_contains($message, 'not authorized'),
            str_contains($message, '(#200)') => 'La cuenta conectada no tiene permisos para publicar en este destino. Revisa la conexión del perfil.',
            str_contains($message, 'rest_cannot_create'),
            str_contains($message, 'no puede crear entradas') => 'El usuario de WordPress no tiene permiso para crear entradas. Revisa la conexión del sitio.',
            str_contains($message, 'timed out'),
            str_contains($message, 'connection'),
            str_contains($message, 'curl error') => 'No fue posible conectarse con el destino. Verifica que el sitio o perfil siga disponible e intenta nuevamente.',
            default => self::fallback($error, $destination),
        };
    }

    private static function fallback(string $error, ?WordPressSite $destination): string
    {
        $name = trim((string) $destination?->name);
        $label = $name !== '' ? "El destino {$name}" : 'El destino';

        return "{$label} rechazó la publicación: {$error}";
    }
}
