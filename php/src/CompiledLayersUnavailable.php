<?php

declare(strict_types=1);

namespace Tonksthebear\ClassyYaml;

/**
 * Classy::fromCompiledLayers() throws this when the compiled layers file is missing, unreadable,
 * of another format version or has invalid metadata. A failed write in Classy::compileLayers()
 * throws a plain \RuntimeException instead.
 */
final class CompiledLayersUnavailable extends \RuntimeException
{
}
