<?php

namespace GlpiPlugin\Tecnicomovel\Controller;

use Document;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Tecnicomovel\Equipment;
use GlpiPlugin\Tecnicomovel\Messages;
use GlpiPlugin\Tecnicomovel\MobileController;
use GlpiPlugin\Tecnicomovel\NewTicket;
use GlpiPlugin\Tecnicomovel\Refused;
use GlpiPlugin\Tecnicomovel\TemplateFormsBridge;
use GlpiPlugin\Tecnicomovel\Text;
use GlpiPlugin\Tecnicomovel\TicketView;
use GlpiPlugin\Tecnicomovel\Uploads;
use GlpiPlugin\Tecnicomovel\Url;
use Item_Ticket;
use ITILFollowup;
use ITILSolution;
use Planning;
use Session;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Ticket;
use TicketTask;

/**
 * Ações (POST, com token CSRF conferido pelo GLPI). Cada uma confere a permissão no
 * servidor e monta a entrada campo a campo: nada do POST é repassado inteiro ao GLPI.
 */
#[SecurityStrategy(Firewall::STRATEGY_CENTRAL_ACCESS)]
final class ActionController extends MobileController
{
    private const MAX_TASK_DURATION = 24 * HOUR_TIMESTAMP;

    #[Route('/novo', name: 'create', methods: ['POST'])]
    public function create(Request $request): Response
    {
        return $this->act($request, static function () use ($request): array {
            if (!Ticket::canCreate()) {
                throw new AccessDeniedHttpException();
            }
            $id = NewTicket::create($request->request->all(), Uploads::collect($request));
            // Quem abre nem sempre pode ver o chamado depois (ex.: aberto para outra pessoa).
            $visible = (new Ticket())->can($id, READ);
            return [
                'message'  => "Chamado $id aberto.",
                'redirect' => $visible ? Url::ticket($id) : Url::to('/'),
            ];
        });
    }

    #[Route('/chamado/{id}/assumir', name: 'assume', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function assume(int $id, Request $request): Response
    {
        return $this->on($id, 'assume', $request, static function (Ticket $ticket): array {
            $updated = $ticket->update([
                'id'           => $ticket->getID(),
                '_itil_assign' => [
                    '_type'            => 'user',
                    'users_id'         => Session::getLoginUserID(),
                    'use_notification' => 1,
                ],
            ]);
            if (!$updated) {
                Messages::refuse('Não foi possível assumir o chamado.');
            }
            return ['message' => 'O chamado agora é seu.'];
        });
    }

    #[Route('/chamado/{id}/acompanhamento', name: 'followup', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function followup(int $id, Request $request): Response
    {
        return $this->on($id, 'followup', $request, function (Ticket $ticket, array $can) use ($request): array {
            $input = [
                'itemtype'   => Ticket::class,
                'items_id'   => $ticket->getID(),
                'content'    => $this->content($request, 'Escreva o acompanhamento.'),
                'is_private' => (int) ($can['private_followup'] && $request->request->getBoolean('private')),
            ] + Uploads::collect($request);
            if (!(new ITILFollowup())->add($input)) {
                Messages::refuse('O acompanhamento não foi gravado.');
            }
            return ['message' => 'Acompanhamento adicionado.'];
        });
    }

    #[Route('/chamado/{id}/tarefa', name: 'task', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function task(int $id, Request $request): Response
    {
        return $this->on($id, 'task', $request, function (Ticket $ticket, array $can) use ($request): array {
            $duration = (int) $request->request->getString('hours') * HOUR_TIMESTAMP
                + (int) $request->request->getString('minutes') * MINUTE_TIMESTAMP;
            if ($duration < 0 || $duration > self::MAX_TASK_DURATION) {
                throw new Refused('Confira o tempo gasto.');
            }
            $input = [
                'tickets_id'    => $ticket->getID(),
                'content'       => $this->content($request, 'Descreva a tarefa.'),
                'actiontime'    => $duration,
                'state'         => $request->request->getBoolean('done') ? Planning::DONE : Planning::TODO,
                'is_private'    => (int) ($can['private_task'] && $request->request->getBoolean('private')),
                'users_id_tech' => Session::getLoginUserID(),
            ] + Uploads::collect($request);
            if (!(new TicketTask())->add($input)) {
                Messages::refuse('A tarefa não foi gravada.');
            }
            return ['message' => 'Tarefa adicionada.'];
        });
    }

    #[Route('/chamado/{id}/tarefa/{task_id}/estado', name: 'task_state', requirements: ['id' => '\d+', 'task_id' => '\d+'], methods: ['POST'])]
    public function taskState(int $id, int $task_id, Request $request): Response
    {
        $this->ticket($id);
        return $this->act($request, static function () use ($id, $task_id, $request): array {
            $task = new TicketTask();
            if (!$task->getFromDB($task_id) || (int) $task->fields['tickets_id'] !== $id) {
                throw new NotFoundHttpException();
            }
            if (
                !$task->can($task_id, READ)
                || !$task->canChangeState()
                || !in_array((int) $task->fields['state'], [Planning::TODO, Planning::DONE], true)
            ) {
                throw new AccessDeniedHttpException();
            }
            $done    = $request->request->getBoolean('done');
            $updated = $task->update([
                'id'              => $task_id,
                'tickets_id'      => $id,
                'state'           => $done ? Planning::DONE : Planning::TODO,
                'users_id_editor' => Session::getLoginUserID(),
            ]);
            if (!$updated) {
                Messages::refuse('A tarefa não foi atualizada.');
            }
            return ['message' => $done ? 'Tarefa concluída.' : 'Tarefa reaberta.'];
        });
    }

    #[Route('/chamado/{id}/anexo', name: 'attach', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function attach(int $id, Request $request): Response
    {
        return $this->on($id, 'attach', $request, static function (Ticket $ticket) use ($request): array {
            $files = Uploads::collect($request);
            if ($files === []) {
                throw new Refused('Escolha ao menos uma foto ou arquivo.');
            }
            $added = 0;
            foreach ($files['_filename'] as $key => $file) {
                $id = (new Document())->add([
                    'itemtype'                => Ticket::class,
                    'items_id'                => $ticket->getID(),
                    'tickets_id'              => $ticket->getID(),
                    'entities_id'             => $ticket->getEntityID(),
                    '_only_if_upload_succeed' => 1,
                    '_filename'               => [$file],
                    '_prefix_filename'        => [$files['_prefix_filename'][$key]],
                ]);
                $added += $id ? 1 : 0;
            }
            if ($added < count($files['_filename'])) {
                Messages::refuse(sprintf('%d de %d arquivos foram anexados.', $added, count($files['_filename'])));
            }
            return ['message' => $added === 1 ? 'Arquivo anexado.' : "$added arquivos anexados."];
        });
    }

    #[Route('/chamado/{id}/solucao', name: 'solution', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function solution(int $id, Request $request): Response
    {
        return $this->on($id, 'solve', $request, function (Ticket $ticket) use ($request): array {
            $input = [
                'itemtype'         => Ticket::class,
                'items_id'         => $ticket->getID(),
                'content'          => $this->content($request, 'Descreva a solução.'),
                'solutiontypes_id' => max(0, (int) $request->request->getString('solutiontypes_id')),
                // Sem isto o GLPI grava os anexos da solução fora da linha do tempo.
                'timeline_position' => Ticket::TIMELINE_RIGHT,
            ] + Uploads::collect($request);
            // O templateforms recusa aqui, por hook, se faltar resposta obrigatória.
            if (!(new ITILSolution())->add($input)) {
                Messages::refuse('A solução não foi gravada.');
            }
            return ['message' => 'Chamado solucionado.'];
        });
    }

    #[Route('/chamado/{id}/equipamento', name: 'link', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function link(int $id, Request $request): Response
    {
        return $this->on($id, 'link', $request, static function (Ticket $ticket) use ($request): array {
            [$itemtype, $items_id] = array_pad(explode(':', $request->request->getString('equipment'), 2), 2, '');
            $item = Equipment::load($itemtype, (int) $items_id);
            if ($item === null) {
                throw new Refused('Equipamento não encontrado.');
            }
            $input = ['tickets_id' => $ticket->getID(), 'itemtype' => $item::class, 'items_id' => $item->getID()];
            if (countElementsInTable(Item_Ticket::getTable(), $input) > 0) {
                throw new Refused('Este equipamento já está no chamado.');
            }
            $link = new Item_Ticket();
            if (!$link->can(-1, CREATE, $input)) {
                throw new AccessDeniedHttpException();
            }
            if (!$link->add($input)) {
                Messages::refuse('O equipamento não foi vinculado.');
            }
            return ['message' => 'Equipamento vinculado ao chamado.'];
        });
    }

    #[Route('/chamado/{id}/formulario', name: 'form', requirements: ['id' => '\d+'], methods: ['POST'])]
    public function form(int $id, Request $request): Response
    {
        return $this->on($id, 'answer', $request, static function (Ticket $ticket) use ($request): array {
            $result = TemplateFormsBridge::save($ticket, $request->request->all('answers'));
            if ($result['invalid'] !== []) {
                throw new Refused(
                    'Confira estas respostas, que não foram gravadas: ' . implode('; ', $result['invalid'])
                    . ($result['saved'] > 0 ? '. As demais foram salvas.' : '.')
                );
            }
            $pending = TemplateFormsBridge::countPending((int) $ticket->getID());
            return ['message' => match ($pending) {
                0       => 'Respostas salvas. Nenhuma obrigatória pendente.',
                1       => 'Respostas salvas. Falta 1 obrigatória.',
                default => "Respostas salvas. Faltam $pending obrigatórias.",
            }];
        });
    }

    /**
     * Ação sobre um chamado que o usuário pode ver e para a qual tem a permissão indicada.
     *
     * @param callable(Ticket, array<string, bool>): array<string, mixed> $action
     */
    private function on(int $id, string $permission, Request $request, callable $action): Response
    {
        $ticket = $this->ticket($id);
        return $this->act($request, static function () use ($ticket, $permission, $action): array {
            $can = TicketView::permissions($ticket);
            if (!$can[$permission]) {
                throw new AccessDeniedHttpException();
            }
            return $action($ticket, $can);
        });
    }

    private function content(Request $request, string $when_empty): string
    {
        $html = Text::toHtml($request->request->getString('content'));
        if ($html === '') {
            throw new Refused($when_empty);
        }
        return $html;
    }
}
