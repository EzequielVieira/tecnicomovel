<?php

namespace GlpiPlugin\Tecnicomovel;

use CommonGLPI;
use Glpi\Application\View\TemplateRenderer;
use Session;
use Ticket;

/**
 * Entradas para a interface móvel dentro da tela normal do GLPI.
 */
class MenuEntry extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Técnico Móvel';
    }

    public static function getMenuContent()
    {
        if (!self::isAvailable()) {
            return false;
        }
        return [
            'title' => self::getTypeName(),
            'page'  => '/plugins/tecnicomovel/',
            'icon'  => 'ti ti-device-mobile',
        ];
    }

    public static function showShortcut(): void
    {
        if (self::isAvailable()) {
            TemplateRenderer::getInstance()->display('@tecnicomovel/shortcut.html.twig', ['url' => Url::to('/')]);
        }
    }

    private static function isAvailable(): bool
    {
        return Session::getCurrentInterface() === 'central' && Ticket::canView();
    }
}
