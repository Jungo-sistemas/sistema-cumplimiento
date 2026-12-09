<?php

namespace App\Support;

use App\Services\OfficeDocumentConverter;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * "Ver" de un archivo adjunto en otra pestaña, sin descargarlo.
 *
 * Se decide por la extensión del nombre original (en el disco se guarda con otro nombre):
 * - PDF y fotos (JPG, PNG, WEBP) se muestran tal cual.
 * - Word, Excel y PowerPoint se convierten a PDF con LibreOffice, y la copia se guarda junto al
 *   original ("<archivo>.preview.pdf") para no convertir cada vez, igual que "Ver" en Procesos.
 * - Lo demás (HEIC de iPhone, que Chrome y Edge no muestran) se descarga como siempre.
 */
class FilePreview
{
    /** El tipo lo pone el sistema según la extensión; nunca se toma del archivo que subieron. */
    private const SHOWN = [
        'pdf'  => 'application/pdf',
        'jpg'  => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png'  => 'image/png',
        'webp' => 'image/webp',
    ];

    private const CONVERTED = ['doc', 'docx', 'xls', 'xlsx', 'ppt', 'pptx'];

    public static function canPreview(string $originalName): bool
    {
        $extension = self::extension($originalName);

        return isset(self::SHOWN[$extension]) || in_array($extension, self::CONVERTED, true);
    }

    /** La copia en PDF de un Word, Excel o PowerPoint (se borra junto con el archivo). */
    public static function previewPath(string $path): string
    {
        return $path . '.preview.pdf';
    }

    /** Muestra el archivo en el navegador; si no se puede, lo descarga. */
    public static function response(string $path, string $originalName): Response
    {
        $disk = Storage::disk('private');
        $extension = self::extension($originalName);
        // nosniff: el navegador respeta el tipo que mandamos y no "adivina" otro por el contenido.
        $headers = ['X-Content-Type-Options' => 'nosniff'];

        if (isset(self::SHOWN[$extension])) {
            return $disk->response($path, $originalName, $headers + ['Content-Type' => self::SHOWN[$extension]]);
        }

        if (in_array($extension, self::CONVERTED, true)) {
            $preview = self::previewPath($path);

            if (! $disk->exists($preview)) {
                $pdf = app(OfficeDocumentConverter::class)->toPdf($disk->path($path), $extension);

                if ($pdf !== null) {
                    $disk->put($preview, $pdf);
                }
            }

            if ($disk->exists($preview)) {
                return $disk->response($preview, pathinfo($originalName, PATHINFO_FILENAME) . '.pdf', $headers + ['Content-Type' => 'application/pdf']);
            }
        }

        // Sin vista previa (HEIC, o LibreOffice no pudo convertirlo): se descarga.
        return $disk->download($path, $originalName);
    }

    private static function extension(string $name): string
    {
        return strtolower(pathinfo($name, PATHINFO_EXTENSION));
    }
}
