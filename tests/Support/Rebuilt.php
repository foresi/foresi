<?php

/*
 * SPDX-License-Identifier: AGPL-3.0-only
 */

declare(strict_types=1);

namespace Foresi\Tests\Support;

/**
 * A service built again with one argument of its constructor changed and the rest as
 * the container gave them, such as a module's writes without the port of an optional
 * module, to test what it does where that module is not installed.
 */
final class Rebuilt
{
    /**
     * @template T of object
     *
     * @param T $service a service whose constructor promotes each of its arguments
     *
     * @return T
     */
    public static function with(object $service, string $argument, mixed $value): object
    {
        $class = new \ReflectionClass($service);
        $constructor = $class->getConstructor() ?? throw new \LogicException($class->getName().' has no constructor.');
        $arguments = [];
        $found = false;
        foreach ($constructor->getParameters() as $parameter) {
            $name = $parameter->getName();
            $found = $found || $argument === $name;
            $arguments[$name] = $argument === $name ? $value : $class->getProperty($name)->getValue($service);
        }
        if (!$found) {
            throw new \LogicException($class->getName().' takes no argument $'.$argument.'.');
        }

        return $class->newInstanceArgs($arguments);
    }
}
