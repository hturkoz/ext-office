<?php

namespace Espo\Modules\ExtOffice\Tools\Office;

use Espo\Core\InjectableFactory;
use Espo\Core\Utils\Metadata;
use RuntimeException;

class EngineFactory
{
    public function __construct(
        private Metadata $metadata,
        private InjectableFactory $injectableFactory,
    ) {}

    public function create(string $format): Engine
    {
        /** @var ?class-string<Engine> $className */
        $className = $this->metadata->get(['app', 'officeEngines', $format, 'implementationClassName']);

        if (!$className) {
            throw new RuntimeException("No office engine for format '$format'.");
        }

        $engine = $this->injectableFactory->create($className);

        if (!$engine instanceof Engine) {
            throw new RuntimeException("Office engine '$className' must implement " . Engine::class . ".");
        }

        return $engine;
    }
}
