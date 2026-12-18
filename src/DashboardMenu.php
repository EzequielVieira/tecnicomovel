<?php

namespace GlpiPlugin\Tecnicomovel;

use CommonGLPI;

/**
 * Entrada "Gestão de chamados" no menu Assistência, só para quem pode abrir o painel.
 */
class DashboardMenu extends CommonGLPI
{
    public static function getTypeName($nb = 0)
    {
        return 'Gestão de chamados';
    }

    public static function getMenuContent()
    {
        if (!Dashboard::canView()) {
            return false;
        }
        return [
            'title' => self::getTypeName(),
            'page'  => '/plugins/tecnicomovel/gestao',
            'icon'  => 'ti ti-chart-bar',
        ];
    }
}
