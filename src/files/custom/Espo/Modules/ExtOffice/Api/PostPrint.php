<?php
/**
 * This file is part of the Hanefi Turkoz - ext-office - EspoCRM extension.
 *
 * Hanefi Turkoz - hanefi.turkoz@gmail.com
 * Copyright (C) 2026 - * Hanefi Turkoz
 *
 * This program is free software: you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation, either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU Affero General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 *
 * The interactive user interfaces in modified source and object code versions
 * of this program must display Appropriate Legal Notices, as required under
 * Section 5 of the GNU Affero General Public License version 3.
 */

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
