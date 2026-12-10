<?php

/**
 * Configuração do Técnico Móvel, aberta pela chave inglesa em Configurar > Plug-ins.
 *
 * @license GPL-3.0-or-later
 */

use Glpi\Application\View\TemplateRenderer;
use GlpiPlugin\Tecnicomovel\Settings;

Session::checkRight('config', UPDATE);

if (isset($_POST['save'])) {
    Settings::save((string) ($_POST['close_mode'] ?? ''), (array) ($_POST['hidden_requesttypes'] ?? []));
    Session::addMessageAfterRedirect('Configuração do Técnico Móvel salva.');
    Html::back();
}

Html::header('Técnico Móvel', '', 'config', 'plugin');
TemplateRenderer::getInstance()->display('@tecnicomovel/config.html.twig', [
    'modes'         => Settings::MODES,
    'mode'          => Settings::closeMode(),
    'request_types' => Settings::requestTypes(),
    'hidden'        => Settings::hiddenRequestTypes(),
    'action'        => Plugin::getWebDir('tecnicomovel') . '/front/config.php',
]);
Html::footer();
