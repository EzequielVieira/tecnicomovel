<?php

namespace GlpiPlugin\Tecnicomovel;

/**
 * Endereços do plugin, respeitando o GLPI instalado em subpasta.
 */
final class Url
{
    public static function to(string $path): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/plugins/tecnicomovel' . $path;
    }

    public static function ticket(int $id): string
    {
        return self::to('/chamado/' . $id);
    }

    public static function equipment(string $itemtype, int $id): string
    {
        return self::to('/equipamento?' . http_build_query(['tipo' => $itemtype, 'id' => $id]));
    }

    public static function document(int $documents_id, int $tickets_id): string
    {
        global $CFG_GLPI;

        return $CFG_GLPI['root_doc'] . '/front/document.send.php?'
            . http_build_query(['docid' => $documents_id, 'itemtype' => 'Ticket', 'items_id' => $tickets_id]);
    }
}
