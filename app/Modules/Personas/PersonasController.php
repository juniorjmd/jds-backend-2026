<?php
declare(strict_types=1);

namespace App\Modules\Personas;

use App\Core\Http\Request;
use App\Core\Http\Response;
use App\Modules\Personas\Services\PersonasService;

class PersonasController
{
    public function __construct(
        private Request $request,
        private PersonasService $service
    ) {
    }

    public function searchOdooPersonTitle(): void
    {
        try {
            $result = $this->service->searchOdooPersonTitle();
            (new Response())
                ->status(200)
                ->json($result)
                ->send();
        } catch (\Exception $e) {
            (new Response())
                ->status(500)
                ->json(['error' => $e->getMessage()])
                ->send();
        }
    }

    public function getClientMasters(): void
    {
        try {
            $result = $this->service->getClientMasters();
            (new Response())
                ->status(200)
                ->json($result)
                ->send();
        } catch (\Exception $e) {
            (new Response())
                ->status(500)
                ->json(['error' => $e->getMessage()])
                ->send();
        }
    }

    public function searchLegacyCatalog(): void
    {
        try {
            $result = $this->service->searchLegacyCatalog($this->request->action() ?? '', $this->request->all());
            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    public function searchLegacyClients(): void
    {
        try {
            $result = $this->service->searchLegacyClients($this->request->all());
            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    public function createLegacyClient(): void
    {
        try {
            $result = $this->service->createLegacyClient($this->request->all());
            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    public function updateLegacyClient(): void
    {
        try {
            $result = $this->service->updateLegacyClient($this->request->all());
            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    public function syncLegacyClientToControl(): void
    {
        try {
            $result = $this->service->syncLegacyClientToControl(
                $this->request->all(),
                (bool) $this->request->input('agregar_a_documento', false),
                (int) $this->request->input('documento_orden', 0)
            );
            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    public function createLegacyClientAndAssignDocument(): void
    {
        try {
            $payload = $this->request->all();
            $payload['_arraydatos'] = $payload['_arraydatos'] ?? $payload['_datos_insert'] ?? [];
            $result = $this->service->syncLegacyClientToControl(
                $payload,
                true,
                (int) $this->request->input('documento_orden', $this->request->input('documento', 0))
            );
            $this->sendLegacyPayload($result);
        } catch (\Throwable $e) {
            $this->sendLegacyError($e);
        }
    }

    private function sendLegacyPayload(array $payload): void
    {
        (new Response())
            ->status(200)
            ->json($payload)
            ->send();
    }

    private function sendLegacyError(\Throwable $e): void
    {
        (new Response())
            ->status(200)
            ->json([
                'error' => $e->getMessage(),
                'msg' => $e->getMessage(),
                'data' => [],
                'numdata' => 0,
            ])
            ->send();
    }
}
