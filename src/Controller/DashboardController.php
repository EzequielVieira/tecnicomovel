<?php

namespace GlpiPlugin\Tecnicomovel\Controller;

use Glpi\Exception\Http\AccessDeniedHttpException;
use Glpi\Http\Firewall;
use Glpi\Security\Attribute\SecurityStrategy;
use GlpiPlugin\Tecnicomovel\Dashboard;
use GlpiPlugin\Tecnicomovel\MobileController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Painel de gestão (GET): panorama, listas e planilhas. Nada aqui altera dados do GLPI.
 */
#[SecurityStrategy(Firewall::STRATEGY_CENTRAL_ACCESS)]
final class DashboardController extends MobileController
{
    #[Route('/gestao', name: 'dashboard', methods: ['GET'])]
    public function index(Request $request): Response
    {
        $data = $this->dashboard($this->query($request))->all();

        return $this->page('gestao', [
            // Dentro de <script>: os escapes impedem que um título feche a tag.
            'data' => json_encode($data, JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    #[Route('/gestao/dados', name: 'dashboard_data', methods: ['GET'])]
    public function data(Request $request): Response
    {
        return $this->reply($this->dashboard($this->query($request))->all());
    }

    #[Route('/gestao/lista', name: 'dashboard_list', methods: ['GET'])]
    public function rows(Request $request): Response
    {
        $query     = $this->query($request);
        $dashboard = $this->dashboard($query);
        $filters   = Dashboard::filters($query);

        return $this->reply($dashboard->list($filters['lista'], max(0, (int) ($query['inicio'] ?? 0))));
    }

    #[Route('/gestao/exportar', name: 'dashboard_export', methods: ['GET'])]
    public function export(Request $request): Response
    {
        $query = $this->query($request);
        $what  = $query['tipo'] ?? '';
        if (!isset(Dashboard::LISTS[$what]) && !isset(Dashboard::SUMMARIES[$what])) {
            $what = Dashboard::filters($query)['lista'];
        }
        $file = sprintf('gestao-%s-%s.csv', $what, date('Y-m-d'));

        return new Response($this->dashboard($query)->csv($what), Response::HTTP_OK, [
            'Content-Type'        => 'text/csv; charset=UTF-8',
            'Content-Disposition' => "attachment; filename=\"$file\"",
            'Cache-Control'       => 'no-store, private',
        ]);
    }

    /** @param array<string, string> $query */
    private function dashboard(array $query): Dashboard
    {
        $this->checkAccess();
        if (!Dashboard::canView()) {
            throw new AccessDeniedHttpException();
        }
        return new Dashboard(Dashboard::filters($query));
    }

    /**
     * Parâmetros do endereço, só os de texto: um `equipe[]=` vira vazio em vez de erro.
     *
     * @return array<string, string>
     */
    private function query(Request $request): array
    {
        $query = [];
        foreach ($request->query->all() as $name => $value) {
            $query[(string) $name] = is_scalar($value) ? (string) $value : '';
        }
        return $query;
    }

    /** @param array<string, mixed> $data */
    private function reply(array $data): JsonResponse
    {
        return new JsonResponse($data, Response::HTTP_OK, ['Cache-Control' => 'no-store, private']);
    }
}
