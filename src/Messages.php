<?php

namespace GlpiPlugin\Tecnicomovel;

/**
 * Mensagens que o núcleo do GLPI e outros plugins deixam na sessão.
 */
final class Messages
{
    /**
     * Retira da sessão as mensagens de um tipo, em texto puro.
     *
     * @return string[]
     */
    public static function take(int $type): array
    {
        $messages = $_SESSION['MESSAGE_AFTER_REDIRECT'][$type] ?? [];
        unset($_SESSION['MESSAGE_AFTER_REDIRECT'][$type]);

        return array_values(array_unique(array_map(
            static fn($html): string => trim(html_entity_decode(
                strip_tags(str_replace(['<br>', '<br/>', '<br />'], "\n", (string) $html)),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            )),
            $messages
        )));
    }

    /** Descarta tudo, para não aparecer depois na tela normal do GLPI. */
    public static function clear(): void
    {
        $_SESSION['MESSAGE_AFTER_REDIRECT'] = [];
    }

    /** Lança a recusa com o motivo informado pelo GLPI ou, sem motivo, com o texto padrão. */
    public static function refuse(string $fallback): never
    {
        $errors = [...self::take(ERROR), ...self::take(WARNING)];
        self::clear();
        throw new Refused($errors === [] ? $fallback : implode("\n", $errors));
    }
}
