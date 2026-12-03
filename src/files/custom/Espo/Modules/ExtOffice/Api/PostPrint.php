<?php

namespace Espo\Modules\ExtOffice\Api;

use Espo\Core\Api\Action;
use Espo\Core\Api\Request;
use Espo\Core\Api\Response;
use Espo\Core\Api\ResponseComposer;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Utils\Metadata;
use Espo\Modules\ExtOffice\Tools\Office\Service;

/**
 * POST Office/print  {entityType, id, templateId, format}
 */
class PostPrint implements Action
{
    public function __construct(
        private Service $service,
        private Metadata $metadata,
    ) {}

    /**
     * @throws BadRequest
     * @throws Error
     * @throws Forbidden
     * @throws NotFound
     */
    public function process(Request $request): Response
    {
        $body = $request->getParsedBody();

        $entityType = $body->entityType ?? null;
        $id = $body->id ?? null;
        $templateId = $body->templateId ?? null;
        $format = $body->format ?? 'Word';

        if (!is_string($entityType) || !is_string($id) || !is_string($templateId) || !is_string($format)) {
            throw new BadRequest("entityType, id and templateId are required.");
        }

        $result = $this->service->generate($entityType, $id, $templateId, $format);

        $extension = $this->metadata->get(['app', 'officeEngines', $format, 'extension']) ?? 'bin';

        return ResponseComposer::json([
            'filename' => $result->getFilename() ?? 'document.' . $extension,
            'mimeType' => $result->getMimeType(),
            'contents' => base64_encode($result->getContents()),
        ]);
    }
}
