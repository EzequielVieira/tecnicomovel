<?php

namespace GlpiPlugin\Tecnicomovel\Controller;

use CommonDBTM;
use Entity;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Tecnicomovel\Equipment;
use GlpiPlugin\Tecnicomovel\MobileController;
use GlpiPlugin\Tecnicomovel\NewTicket;
use GlpiPlugin\Tecnicomovel\Refused;
use ITILCategory;
use Location;
use Session;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Ticket;
use User;

/**
 * Consultas em JSON usadas pelas telas (GET, sem alterar dados do GLPI).
 */
#[SecurityStrategy(Firewall::STRATEGY_CENTRAL_ACCESS)]
final class LookupController extends MobileController
{
    private const LIMIT = 40;

    /** Token novo antes de cada envio: a tela pode ficar horas aberta no bolso do técnico. */
    #[Route('/token', name: 'token', methods: ['GET'])]
    public function token(): Response
    {
        $this->checkAccess();
        return $this->json(['token' => Session::getNewCSRFToken()]);
    }

    #[Route('/busca/{what}', name: 'lookup', requirements: ['what' => 'categoria|local|entidade|requerente|equipamento'], methods: ['GET'])]
    public function lookup(string $what, Request $request): Response
    {
        $this->checkAccess();
        $text        = mb_substr(trim($request->query->getString('q')), 0, 100);
        $entities_id = (int) $request->query->getString('entidade', (string) $_SESSION['glpiactive_entity']);
        if (!Session::haveAccessToEntity($entities_id)) {
            return $this->json(['items' => []]);
        }

        $kind  = (int) $request->query->getString('tipo') === Ticket::DEMAND_TYPE ? 'is_request' : 'is_incident';
        $items = match ($what) {
            'categoria'   => $this->tree(ITILCategory::class, $text, $this->inEntity(ITILCategory::class, $entities_id) + [$kind => 1]),
            'local'       => $this->tree(Location::class, $text, $this->inEntity(Location::class, $entities_id)),
            'entidade'    => $this->tree(Entity::class, $text, ['id' => array_values($_SESSION['glpiactiveentities'])]),
            'requerente'  => $this->users($text, $entities_id),
            'equipamento' => array_map(self::equipmentOption(...), Equipment::search($text, $entities_id, (int) $request->query->getString('local'))),
        };
        return $this->json(['items' => $items]);
    }

    #[Route('/novo/campos', name: 'rules', methods: ['GET'])]
    public function rules(Request $request): Response
    {
        $this->checkAccess();
        return $this->answer(static function () use ($request): array {
            $entities_id = (int) $request->query->getString('entidade');
            if (!Ticket::canCreate() || !Session::haveAccessToEntity($entities_id)) {
                throw new Refused('Você não pode abrir chamados nesta entidade.');
            }
            $type      = (int) $request->query->getString('tipo');
            $templates = [];
            foreach (NewTicket::templates($entities_id) as $id => $name) {
                $templates[] = ['id' => $id, 'text' => $name];
            }
            return NewTicket::rules(
                $entities_id,
                (int) $request->query->getString('modelo'),
                $type === Ticket::DEMAND_TYPE ? $type : Ticket::INCIDENT_TYPE,
                (int) $request->query->getString('categoria')
            ) + ['templates' => $templates];
        });
    }

    /**
     * @param class-string<CommonDBTM> $class
     * @return array<int|string, mixed>
     */
    private function inEntity(string $class, int $entities_id): array
    {
        return getEntitiesRestrictCriteria($class::getTable(), '', $entities_id, true);
    }

    /**
     * @param class-string<CommonDBTM> $class
     * @param array<int|string, mixed> $where
     * @return array<int, array{id: int, text: string}>
     */
    private function tree(string $class, string $text, array $where): array
    {
        global $DB;

        if ($text !== '') {
            $where['completename'] = ['LIKE', '%' . addcslashes($text, '%_\\') . '%'];
        }
        $rows = $DB->request([
            'SELECT' => ['id', 'completename'],
            'FROM'   => $class::getTable(),
            'WHERE'  => $where,
            'ORDER'  => 'completename',
            'LIMIT'  => self::LIMIT,
        ]);
        $items = [];
        foreach ($rows as $row) {
            $items[] = ['id' => (int) $row['id'], 'text' => (string) $row['completename']];
        }
        return $items;
    }

    /** @return array<int, array{id: int, text: string}> */
    private function users(string $text, int $entities_id): array
    {
        $items = [];
        foreach (User::getSqlSearchResult(false, 'all', $entities_id, 0, [], $text, 0, self::LIMIT) as $row) {
            $items[] = [
                'id'   => (int) $row['id'],
                'text' => formatUserName($row['id'], $row['name'], $row['realname'], $row['firstname']),
            ];
        }
        return $items;
    }

    /** @return array{id: string, text: string, detail: string} */
    private static function equipmentOption(CommonDBTM $item): array
    {
        $data = Equipment::describe($item);
        return [
            'id'     => $data['itemtype'] . ':' . $data['id'],
            'text'   => $data['name'],
            'detail' => $data['detail'],
        ];
    }

    /** @param callable(): array<string, mixed> $query */
    private function answer(callable $query): JsonResponse
    {
        try {
            return $this->json($query());
        } catch (Refused $refused) {
            return $this->json(['message' => $refused->getMessage()], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
    }

    /** @param array<string, mixed> $data */
    private function json(array $data, int $status = Response::HTTP_OK): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private']);
    }
}
