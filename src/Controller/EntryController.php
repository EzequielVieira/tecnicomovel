<?php

namespace GlpiPlugin\Tecnicomovel\Controller;

use Glpi\Controller\AbstractController;
use Glpi\Http\Firewall;
use Glpi\Http\RedirectResponse;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Tecnicomovel\Url;
use Session;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Endereço do ícone na tela inicial do celular. É público, mas só redireciona: com sessão,
 * para a lista; sem sessão, direto para o login, sem o aviso de "sessão expirada".
 */
#[SecurityStrategy(Firewall::STRATEGY_NO_CHECK)]
final class EntryController extends AbstractController
{
    #[Route('/entrar', name: 'entry', methods: ['GET'])]
    public function __invoke(): Response
    {
        global $CFG_GLPI;

        return new RedirectResponse(
            Session::getLoginUserID() !== false
                ? Url::to('/')
                : $CFG_GLPI['root_doc'] . '/?redirect=' . rawurlencode('/plugins/tecnicomovel/')
        );
    }
}
