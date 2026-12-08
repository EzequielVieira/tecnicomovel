<?php

namespace GlpiPlugin\Tecnicomovel;

use Glpi\RichText\RichText;

/**
 * Conversões entre o que o técnico digita ou lê e o que o GLPI guarda.
 */
final class Text
{
    /** Texto digitado -> HTML, que é como o GLPI guarda descrições e acompanhamentos. */
    public static function toHtml(string $text): string
    {
        $text = trim(str_replace(["\r\n", "\r"], "\n", $text));
        return $text === '' ? '' : '<p>' . str_replace("\n", '<br>', htmlescape($text)) . '</p>';
    }

    /** HTML do GLPI -> texto com quebras de linha, sem imagens nem endereços de links. */
    public static function fromHtml(string $html): string
    {
        $text = trim(RichText::getTextFromHtml($html, true, true, false, true));
        return preg_replace('/^[[:blank:]]*[*] /mu', '• ', $text) ?? $text;
    }

    /** "Lima Bruno" -> "LB" */
    public static function initials(string $name): string
    {
        $words = preg_split('/[^\p{L}\p{N}]+/u', $name, -1, PREG_SPLIT_NO_EMPTY) ?: ['?'];
        $last  = count($words) > 1 ? end($words) : '';
        return mb_strtoupper(mb_substr($words[0], 0, 1) . mb_substr($last, 0, 1));
    }

    /** "há 5 min", "há 3 h", "ontem", "há 4 dias" ou a data. */
    public static function ago(?string $datetime): string
    {
        $time = $datetime ? strtotime($datetime) : false;
        if ($time === false) {
            return '';
        }
        $seconds = strtotime($_SESSION['glpi_currenttime']) - $time;
        $days    = (int) round((strtotime('today') - strtotime(date('Y-m-d', $time))) / DAY_TIMESTAMP);

        return match (true) {
            $seconds < 0                    => date('d/m/Y H:i', $time),
            $seconds < MINUTE_TIMESTAMP     => 'agora',
            $seconds < HOUR_TIMESTAMP       => sprintf('há %d min', intdiv($seconds, MINUTE_TIMESTAMP)),
            $days === 0                     => sprintf('há %d h', intdiv($seconds, HOUR_TIMESTAMP)),
            $days === 1                     => 'ontem',
            $days < 7                       => sprintf('há %d dias', $days),
            default                         => date('d/m/Y', $time),
        };
    }

    public static function dateTime(?string $datetime): string
    {
        $time = $datetime ? strtotime($datetime) : false;
        return $time === false ? '' : date('d/m/Y H:i', $time);
    }

    /** "08/12/2026, 14:00 às 15:30" */
    public static function period(?string $begin, ?string $end): string
    {
        if (!$begin || !$end) {
            return '';
        }
        $same_day = substr($begin, 0, 10) === substr($end, 0, 10);
        return $same_day
            ? date('d/m/Y, H:i', strtotime($begin)) . ' às ' . date('H:i', strtotime($end))
            : self::dateTime($begin) . ' a ' . self::dateTime($end);
    }

    public static function duration(int $seconds): string
    {
        $minutes = intdiv($seconds, MINUTE_TIMESTAMP);
        return match (true) {
            $minutes === 0      => '',
            $minutes < 60       => $minutes . ' min',
            $minutes % 60 === 0 => intdiv($minutes, 60) . ' h',
            default             => sprintf('%d h %02d min', intdiv($minutes, 60), $minutes % 60),
        };
    }
}
