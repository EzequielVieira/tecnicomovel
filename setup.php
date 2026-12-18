<?php

/**
 * Técnico Móvel - plugin para GLPI 11
 *
 * Interface para celular e tablet em que o técnico atende e abre chamados.
 *
 * @license GPL-3.0-or-later
 */

use Glpi\Plugin\Hooks;
use GlpiPlugin\Tecnicomovel\DashboardMenu;
use GlpiPlugin\Tecnicomovel\MenuEntry;

define('PLUGIN_TECNICOMOVEL_VERSION', '1.4.0');
define('PLUGIN_TECNICOMOVEL_MIN_GLPI', '11.0.0');
define('PLUGIN_TECNICOMOVEL_MAX_GLPI', '11.0.99');

function plugin_version_tecnicomovel(): array
{
    return [
        'name'         => 'Técnico Móvel',
        'version'      => PLUGIN_TECNICOMOVEL_VERSION,
        'author'       => 'Técnico Móvel contributors',
        'license'      => 'GPLv3+',
        'homepage'     => '',
        'requirements' => [
            'glpi' => [
                'min' => PLUGIN_TECNICOMOVEL_MIN_GLPI,
                'max' => PLUGIN_TECNICOMOVEL_MAX_GLPI,
            ],
            'php'  => ['min' => '8.2'],
        ],
    ];
}

function plugin_init_tecnicomovel(): void
{
    global $PLUGIN_HOOKS;

    if (!Plugin::isPluginActive('tecnicomovel')) {
        return;
    }

    // Entradas "Técnico Móvel" e "Gestão de chamados" no menu Assistência.
    $PLUGIN_HOOKS[Hooks::MENU_TOADD]['tecnicomovel'] = ['helpdesk' => [MenuEntry::class, DashboardMenu::class]];

    // Atalho na página inicial do GLPI, visível só em telas pequenas.
    $PLUGIN_HOOKS[Hooks::DISPLAY_CENTRAL]['tecnicomovel'] = [MenuEntry::class, 'showShortcut'];

    // Chave inglesa em Configurar > Plug-ins: fechamento e modelos escondidos.
    $PLUGIN_HOOKS[Hooks::CONFIG_PAGE]['tecnicomovel'] = 'front/config.php';
}
