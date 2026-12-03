<?php

namespace Espo\Modules\ExtOffice\Tools\Office;

use Espo\ORM\Entity;
use Espo\Tools\Pdf\Data;
use Espo\Tools\Pdf\Params;
use Espo\Tools\Pdf\Template;

/**
 * An office document engine (Word, later Excel / PowerPoint).
 * Declared in the metadata `app.officeEngines`.
 */
interface Engine
{
    /**
     * @return string Binary contents of the generated document.
     */
    public function print(Template $template, Entity $entity, Params $params, Data $data): string;
}
