<?php

namespace App\Support;

use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Ver" de un archivo adjunto en otra pestaña, sin descargarlo.
 *
 * Se decide por la extensión del nombre original (en el disco se guarda con otro nombre):
 * - PDF y fotos (JPG, PNG, WEBP) se muestran tal cual.
 * - Lo demás se descarga como siempre. Word, Excel y PowerPoint NO se convierten a PDF: aquí los
 *   sube cualquier auditado, y pasar archivos de cualquier usuario por LibreOffice en el servidor es
 *   un riesgo de seguridad (en Procesos solo los suben administradores). HEIC tampoco: Chrome y
 *   Edge no lo muestran.
 */
class FilePreview
{
    /** El tipo lo pone el sistema según la extensión; nunca se toma del archivo que subieron. */
    private const SHOWN = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'jfif' => 'image/jpeg', // así guardan a veces las imágenes Chrome y Edge en Windows
        'png'  => 'image/png',
        'webp' => 'image/webp',
    ];

    public static function canPreview(string $originalName): bool
    {
        return isset(self::SHOWN[self::extension($originalName)]);
    }

    /** Muestra el archivo en el navegador; si no se puede, lo descarga. */
    public static function response(string $path, string $originalName): Response
    {
        $disk = Storage::disk('private');
        $type = self::SHOWN[self::extension($originalName)] ?? null;

        if ($type === null) {
            return $disk->download($path, $originalName);
        }

        // nosniff: el navegador respeta el tipo que mandamos y no "adivina" otro por el contenido.
        return $disk->response($path, $originalName, ['Content-Type' => $type, 'X-Content-Type-Options' => 'nosniff']);
    }

    private static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }
}
