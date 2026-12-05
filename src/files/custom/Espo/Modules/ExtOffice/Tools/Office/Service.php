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

namespace Espo\Modules\ExtOffice\Tools\Office;

use Espo\Core\Acl;
use Espo\Core\Exceptions\BadRequest;
use Espo\Core\Exceptions\Error;
use Espo\Core\Exceptions\Forbidden;
use Espo\Core\Exceptions\NotFound;
use Espo\Core\Record\ServiceContainer;
use Espo\Core\Utils\DateTime;
use Espo\Core\Utils\Metadata;
use Espo\Core\Utils\Util;
use Espo\Entities\Template as TemplateEntity;
use Espo\ORM\Entity;
use Espo\ORM\EntityManager;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Data\DataLoaderManager;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\TemplateWrapper;

/**
 * Mirrors Espo\Tools\Pdf\Service, but delegates to an office engine.
 */
class Service
{
    public function __construct(
        private EntityManager $entityManager,
        private Acl $acl,
        private ServiceContainer $serviceContainer,
        private DataLoaderManager $dataLoaderManager,
        private Metadata $metadata,
        private DateTime $dateTime,
        private EngineFactory $engineFactory,
    ) {}

    /**
     * @throws BadRequest
     * @throws Error
     * @throws NotFound
     * @throws Forbidden
     */
    public function generate(
        string $entityType,
        string $id,
        string $templateId,
        string $format,
        ?Params $params = null,
        ?Data $data = null,
    ): Result {

        $defs = $this->metadata->get(['app', 'officeEngines', $format]);

        if (!$defs) {
            throw new BadRequest("Unknown format '$format'.");
        }

        $params = $params ?? Params::create()->withAcl(true);

        $applyAcl = $params->applyAcl();

        $entity = $this->entityManager->getEntityById($entityType, $id);

        if (!$entity) {
            throw new NotFound("Record not found.");
        }

        $template = $this->entityManager
            ->getRDBRepositoryByClass(TemplateEntity::class)
            ->getById($templateId);

        if (!$template) {
            throw new NotFound("Template not found.");
        }

        if (!$template->isActive()) {
            throw new Forbidden("Template is not active.");
        }

        if ($applyAcl && !$this->acl->checkEntityRead($entity)) {
            throw new Forbidden("No access to record.");
        }

        if ($applyAcl && !$this->acl->checkEntityRead($template)) {
            throw new Forbidden("No access to template.");
        }

        if ($template->getTargetEntityType() !== $entityType) {
            throw new Error("Not matching entity types.");
        }

        $service = $this->serviceContainer->get($entityType);

        $service->loadAdditionalFields($entity);

        if (method_exists($service, 'loadAdditionalFieldsForPdf')) {
            $service->loadAdditionalFieldsForPdf($entity);
        }

        $data = $this->dataLoaderManager->load($entity, $params, $data);

        $engine = $this->engineFactory->create($format);

        $contents = $engine->print(new TemplateWrapper($template), $entity, $params, $data);

        $extension = $defs['extension'] ?? 'bin';
        $mimeType = $defs['mimeType'] ?? 'application/octet-stream';

        return new Result(
            $contents,
            $this->prepareFilename($entity, $template, $params, $extension),
            $mimeType
        );
    }

    private function prepareFilename(
        Entity $entity,
        TemplateEntity $template,
        Params $params,
        string $extension
    ): ?string {

        $filename = $template->getFilename() ?? null;

        if (!$filename) {
            return null;
        }

        $forbiddenAttributeList = $this->acl->getScopeForbiddenAttributeList($entity->getEntityType());

        foreach ($entity->getAttributeList() as $attribute) {
            $value = $entity->get($attribute);

            if (!is_scalar($value)) {
                continue;
            }

            if ($params->applyAcl() && in_array($attribute, $forbiddenAttributeList)) {
                continue;
            }

            $filename = str_replace('{{' . $attribute . '}}', (string) $value, $filename);
        }

        $today = $this->dateTime->getTodayString(null, DateTime::SYSTEM_DATE_FORMAT);
        $filename = str_replace('{{today}}', $today, $filename);

        // Drop a trailing .pdf, the template filename is shared with print-to-pdf.
        if (str_ends_with(strtolower($filename), '.pdf')) {
            $filename = substr($filename, 0, -4);
        }

        if (!str_ends_with(strtolower($filename), '.' . $extension)) {
            $filename .= '.' . $extension;
        }

        return Util::sanitizeFileName($filename) ?: null;
    }
}
