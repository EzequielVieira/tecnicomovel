<?php

namespace GlpiPlugin\Tecnicomovel;

use Glpi\Controller\AbstractController;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\MethodNotAllowedHttpException;
use Ticket;
use TicketTask;

/**
 * Base das rotas do plugin. Cada controlador declara `STRATEGY_CENTRAL_ACCESS`, que barra
 * o autoatendimento. Não dá para contar com a regra padrão do GLPI: como a pasta `public/`
 * existe, ele trata a raiz do plugin como script antigo e exige só uma sessão.
 */
abstract class MobileController extends AbstractController
{
    /** @param array<string, mixed> $parameters */
    protected function page(string $template, array $parameters): Response
    {
        global $CFG_GLPI;

        $this->checkAccess();
        $parameters += [
            'urls' => [
                'home'    => Url::to('/'),
                'agenda'  => Url::to('/agenda'),
                'new'     => Url::to('/novo'),
                'create'  => Url::to('/novo/abrir'),
                'gestao'  => Url::to('/gestao'),
                'base'    => Url::to(''),
                'logos'   => $CFG_GLPI['root_doc'] . '/pics/logos',
                'desktop' => $CFG_GLPI['root_doc'] . '/front/central.php',
                'logout'  => $CFG_GLPI['root_doc'] . '/front/logout.php?noAUTO=1',
            ],
            'version'    => PLUGIN_TECNICOMOVEL_VERSION . '-' . max(array_map(filemtime(...), glob(dirname(__DIR__) . '/public/*.*'))),
            'can_create' => Ticket::canCreate(),
            'can_manage' => Dashboard::canView(),
            'can_agenda' => TicketTask::canView(),
            'me'         => [
                'name'    => getUserName(Session::getLoginUserID()),
                'profile' => $_SESSION['glpiactiveprofile']['name'] ?? '',
                'entity'  => $_SESSION['glpiactive_entity_shortname'] ?? '',
            ],
        ];

        $response = $this->render("@tecnicomovel/$template.html.twig", $parameters);
        $response->headers->set('Cache-Control', 'no-store, private');
        return $response;
    }

    protected function checkAccess(): void
    {
        if (!Ticket::canView()) {
            throw new AccessDeniedHttpException();
        }
        // Rótulos do núcleo (situação, prioridade, erros) no idioma desta interface.
        Session::loadLanguage('pt_BR');
    }

    protected function ticket(int $id): Ticket
    {
        $this->checkAccess();
        $ticket = new Ticket();
        if (!$ticket->getFromDB($id)) {
            throw new NotFoundHttpException();
        }
        if (!$ticket->can($id, READ)) {
            throw new AccessDeniedHttpException();
        }
        return $ticket;
    }

    /**
     * Executa uma ação e responde em JSON. Se o celular repetir o envio porque perdeu a
     * resposta, devolve o primeiro resultado em vez de gravar de novo.
     *
     * Só aceita POST, porque o GLPI não confere o token CSRF nos outros métodos.
     *
     * @param callable(): array<string, mixed> $action
     */
    protected function act(Request $request, callable $action): JsonResponse
    {
        if ($request->getRealMethod() !== Request::METHOD_POST) {
            throw new MethodNotAllowedHttpException([Request::METHOD_POST]);
        }
        $this->checkAccess();
        $key  = (string) $request->headers->get('X-Envio-Id', '');
        $done = $_SESSION['plugin_tecnicomovel_done'] ?? [];
        if ($key !== '' && isset($done[$key])) {
            return new JsonResponse($done[$key]);
        }

        Messages::clear();
        try {
            $result = $action();
        } catch (Refused $refused) {
            return new JsonResponse(['message' => $refused->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        } finally {
            Messages::clear();
        }

        if (preg_match('/^[\w-]{8,64}$/', $key) === 1) {
            $done[$key] = $result;
            $_SESSION['plugin_tecnicomovel_done'] = array_slice($done, -20, null, true);
        }
        return new JsonResponse($result);
    }
}
