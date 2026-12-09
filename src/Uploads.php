<?php

namespace GlpiPlugin\Tecnicomovel;

use Document;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\Request;

/**
 * Recebe os arquivos do celular e os entrega ao GLPI no formato que os formulários
 * dele usam (`_filename` / `_prefix_filename`, com o arquivo em GLPI_TMP_DIR).
 */
final class Uploads
{
    private const MAX_FILES = 10;
    private const IMAGES    = ['jpg', 'jpeg', 'png', 'gif', 'webp', 'heic', 'heif', 'bmp'];

    /**
     * @param bool $images_only para as fotos das perguntas do formulário
     * @return array{_filename?: string[], _prefix_filename?: string[]}
     */
    public static function collect(Request $request, bool $images_only = false): array
    {
        $files = $request->files->all()['arquivos'] ?? [];
        if (!is_array($files) || $files === []) {
            return [];
        }
        if (count($files) > self::MAX_FILES) {
            throw new Refused(sprintf('Envie no máximo %d arquivos por vez.', self::MAX_FILES));
        }

        // Valida todos antes de mover qualquer um.
        $names = [];
        foreach ($files as $key => $file) {
            $names[$key] = self::validName($file);
            if ($images_only && !in_array(strtolower(pathinfo($names[$key], PATHINFO_EXTENSION)), self::IMAGES, true)) {
                throw new Refused(sprintf('Aqui só vão fotos: "%s".', $names[$key]));
            }
        }

        $input = [];
        foreach ($files as $key => $file) {
            $prefix = uniqid('', true);
            $file->move(GLPI_TMP_DIR, $prefix . $names[$key]);
            $input['_filename'][]        = $prefix . $names[$key];
            $input['_prefix_filename'][] = $prefix;
        }
        return $input;
    }

    private static function validName(mixed $file): string
    {
        if (!$file instanceof UploadedFile) {
            throw new Refused('Arquivo inválido.');
        }
        $name = basename(str_replace('\\', '/', $file->getClientOriginalName()));
        $name = trim((string) preg_replace('/[^\p{L}\p{N}._ ()-]+/u', '_', $name), '. ');
        $name = mb_substr($name, -120);

        if (!$file->isValid()) {
            throw new Refused(match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => sprintf('O arquivo "%s" é grande demais para o servidor.', $name),
                default                                  => sprintf('O arquivo "%s" não chegou inteiro. Tente de novo.', $name),
            });
        }
        if (
            !str_contains($name, '.')
            || Document::isValidDoc($name) === ''
            || (GLPI_DISALLOWED_UPLOADS_PATTERN !== '' && preg_match(GLPI_DISALLOWED_UPLOADS_PATTERN, $name) === 1)
        ) {
            throw new Refused(sprintf('O GLPI não aceita este tipo de arquivo: "%s".', $name));
        }
        return $name;
    }
}
