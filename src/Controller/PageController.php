<?php

namespace GlpiPlugin\Tecnicomovel\Controller;

use Dropdown;
use Entity;
use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Exception\Http\NotFoundHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Tecnicomovel\Agenda;
use GlpiPlugin\Tecnicomovel\Equipment;
use GlpiPlugin\Tecnicomovel\MobileController;
use GlpiPlugin\Tecnicomovel\NewTicket;
use GlpiPlugin\Tecnicomovel\Report;
use GlpiPlugin\Tecnicomovel\Settings;
use GlpiPlugin\Tecnicomovel\TemplateFormsBridge;
use GlpiPlugin\Tecnicomovel\TicketList;
use GlpiPlugin\Tecnicomovel\TicketView;
use GlpiPlugin\Tecnicomovel\Url;
use Session;
use SolutionType;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Ticket;
use TicketTask;

/**
 * Telas (GET).
 */
#[SecurityStrategy(Firewall::STRATEGY_CENTRAL_ACCESS)]
final class PageController extends MobileController
{
    #[Route('/', name: 'home', methods: ['GET'])]
    public function home(Request $request): Response
    {
        $this->checkAccess();
        $pick = static fn(string $name, array $options, string $default): string
            => isset($options[$request->query->getString($name)]) ? $request->query->getString($name) : $default;

        $filters = [
            'fila'       => $pick('fila', TicketList::QUEUES, 'meus'),
            'situacao'   => $pick('situacao', TicketList::SITUATIONS, 'abertos'),
            'ordem'      => $pick('ordem', TicketList::SORTS, 'recentes'),
            'prioridade' => max(0, min(6, (int) $request->query->getString('prioridade'))),
            'busca'      => mb_substr(trim($request->query->getString('busca')), 0, 100),
        ];
        $start  = max(0, (int) $request->query->getString('inicio'));
        $result = TicketList::fetch(
            $filters['fila'],
            $filters['situacao'],
            $filters['ordem'],
            $filters['prioridade'],
            $filters['busca'],
            $start
        );
        $next = $start + TicketList::PAGE_SIZE;

        $data = [
            'cards'    => $result['cards'],
            'total'    => $result['total'],
            'next_url' => $next < $result['total']
                ? Url::to('/?' . http_build_query($filters + ['inicio' => $next, 'parcial' => 1]))
                : '',
        ];
        if ($request->query->has('parcial')) {
            return $this->page('cards', $data);
        }

        $priorities = [];
        foreach (range(6, 1) as $priority) {
            $priorities[$priority] = Ticket::getPriorityName($priority);
        }
        return $this->page('home', $data + [
            'filters'    => $filters,
            'counts'     => TicketList::counts(),
            'queues'     => TicketList::QUEUES,
            'section_names' => TicketList::SECTIONS,
            'situations' => TicketList::SITUATIONS,
            'sorts'      => TicketList::SORTS,
            'priorities' => $priorities,
            'has_groups' => ($_SESSION['glpigroups'] ?? []) !== [],
        ]);
    }

    #[Route('/agenda', name: 'agenda', methods: ['GET'])]
    public function agenda(): Response
    {
        $this->checkAccess();
        if (!TicketTask::canView()) {
            throw new AccessDeniedHttpException();
        }
        return $this->page('agenda', ['days' => Agenda::days()]);
    }

    #[Route('/chamado/{id}', name: 'ticket', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function show(int $id): Response
    {
        $ticket = $this->ticket($id);
        $can    = TicketView::permissions($ticket);

        return $this->page('ticket', [
            'ticket'          => TicketView::details($ticket),
            'timeline'        => TicketView::history($ticket),
            'can'             => $can,
            'form'            => TemplateFormsBridge::describe($ticket),
            'solution_types'  => $can['solve'] ? $this->solutionTypes($ticket) : [],
            // Fechar ao solucionar: 'close' sempre, 'choose' quando o técnico marcar.
            'close_mode'      => $can['solve'] && Settings::canClose($ticket) ? Settings::closeMode() : Settings::SOLVE,
            'default_private' => [
                'followup' => !empty($_SESSION['glpifollowup_private']),
                'task'     => !empty($_SESSION['glpitask_private']),
            ],
            'desktop_url'     => $ticket->getLinkURL(),
        ]);
    }

    #[Route('/chamado/{id}/relatorio', name: 'report', requirements: ['id' => '\d+'], methods: ['GET'])]
    public function report(int $id): Response
    {
        $ticket = $this->ticket($id);
        return new Response(Report::render($ticket), Response::HTTP_OK, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => "inline; filename=\"chamado-$id.pdf\"",
            'Cache-Control'       => 'no-store, private',
        ]);
    }

    #[Route('/novo', name: 'new', methods: ['GET'])]
    public function create(Request $request): Response
    {
        global $CFG_GLPI;

        $this->checkAccess();
        if (!Ticket::canCreate()) {
            throw new AccessDeniedHttpException();
        }
        $entities_id = (int) $_SESSION['glpiactive_entity'];
        $item        = Equipment::load($request->query->getString('tipo'), (int) $request->query->getString('id'));
        // O chamado de um equipamento nasce na entidade dele, quando o técnico tem acesso.
        if ($item !== null && $item->isEntityAssign() && Session::haveAccessToEntity($item->getEntityID())) {
            $entities_id = $item->getEntityID();
        }

        $urgencies = [];
        foreach (range(1, 5) as $urgency) {
            if ($CFG_GLPI['urgency_mask'] & (1 << $urgency)) {
                $urgencies[$urgency] = Ticket::getUrgencyName($urgency);
            }
        }
        $type = (int) Entity::getUsedConfig('tickettype', $entities_id, '', Ticket::INCIDENT_TYPE);

        return $this->page('new', [
            'entity'        => ['id' => $entities_id, 'text' => Dropdown::getDropdownName('glpi_entities', $entities_id)],
            'many_entities' => count($_SESSION['glpiactiveentities']) > 1,
            'templates'     => NewTicket::templates($entities_id),
            'types'         => Ticket::getTypes(),
            'urgencies'     => $urgencies,
            'rules'         => NewTicket::rules($entities_id, 0, $type, 0),
            'equipment'     => $item === null ? null : Equipment::describe($item),
            'can_assign_me' => NewTicket::canAssignToMe(),
            'assign_me'     => !empty($_SESSION['glpiset_default_tech']),
            'desktop_url'   => Ticket::getFormURL(),
        ]);
    }

    #[Route('/equipamento', name: 'equipment', methods: ['GET'])]
    public function equipment(Request $request): Response
    {
        $this->checkAccess();
        $item = Equipment::load($request->query->getString('tipo'), (int) $request->query->getString('id'));
        if ($item === null) {
            throw new NotFoundHttpException();
        }
        return $this->page('equipment', Equipment::page($item));
    }

    /** @return array<int, string> */
    private function solutionTypes(Ticket $ticket): array
    {
        global $DB;

        $rows = $DB->request([
            'SELECT' => ['id', 'name'],
            'FROM'   => SolutionType::getTable(),
            'WHERE'  => getEntitiesRestrictCriteria(SolutionType::getTable(), '', $ticket->getEntityID(), true),
            'ORDER'  => 'name',
        ]);
        return array_column(iterator_to_array($rows), 'name', 'id');
    }
}
