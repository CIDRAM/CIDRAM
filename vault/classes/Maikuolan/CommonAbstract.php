<?php
/**
 * Common abstract for the common classes package (last modified: 2026.11.27).
 *
 * This file is a part of the "common classes package", utilised by a number of
 * packages and projects, including CIDRAM and phpMussel.
 * @link https://github.com/Maikuolan/Common
 *
 * License: GNU/GPLv2
 * @see LICENSE.txt
 *
 * "COMMON CLASSES PACKAGE" COPYRIGHT 2019 and beyond by Caleb Mazalevskis.
 */

namespace Maikuolan\Common;

abstract class CommonAbstract
{
    /**
     * @var string Common Classes Package tag/release version.
     * @link https://github.com/Maikuolan/Common/tags
     */
    public const VERSION = '2.16.3';

    /**
     * Traverse data path.
     *
     * @param mixed $Data The data to traverse.
     * @param string|array $Path The path to traverse.
     * @param bool $AllowNonScalar Whether to allow non-scalar returns.
     * @param bool $AllowMethodCalls Whether to allow method calls.
     * @return mixed The traversed data, or an empty string on failure.
     */
    public function dataTraverse(&$Data, $Path = [], bool $AllowNonScalar = false, bool $AllowMethodCalls = false)
    {
        if (!\is_array($Path)) {
            $Path = \preg_split('~(?<!\\\\)\\.~', $Path) ?: [];
        }
        $Segment = \array_shift($Path);
        if ($Segment === null || \strlen($Segment) === 0) {
            return $AllowNonScalar || \is_scalar($Data) ? $Data : '';
        }
        $Segment = \str_replace('\.', '.', $Segment);
        if ($Data instanceof \Maikuolan\Common\LazyArray) {
            $Data->trigger();
            $Data = $Data->Data;
        }
        if (\is_array($Data)) {
            if (\preg_match('~^(?:keys|flip|pop|shift)\\(\\)$~i', $Segment)) {
                $Segment = 'array_' . \substr($Segment, 0, -2);
                $Working = $Segment($Data);
                return $this->dataTraverse($Working, $Path, $AllowNonScalar, $AllowMethodCalls);
            }
            return isset($Data[$Segment]) ? $this->dataTraverse($Data[$Segment], $Path, $AllowNonScalar, $AllowMethodCalls) : '';
        }
        if (\is_object($Data)) {
            if (\property_exists($Data, $Segment)) {
                return $this->dataTraverse($Data->$Segment, $Path, $AllowNonScalar, $AllowMethodCalls);
            }
            if ($AllowMethodCalls && \method_exists($Data, $Segment)) {
                $Working = $Data->{$Segment}(...$Path);
                return $this->dataTraverse($Working, [], $AllowNonScalar);
            }
        }
        if (
            (\is_string($Data) && \preg_match('~^(?:str(?:tolower|toupper|len)|trim)\\(\\)$~i', $Segment)) ||
            (\is_numeric($Data) && \preg_match('~^(?:floor|ceil)\\(\\)$~i', $Segment))
        ) {
            $Segment = \substr($Segment, 0, -2);
            $Working = $Segment($Data);
            return $this->dataTraverse($Working, $Path, $AllowNonScalar, $AllowMethodCalls);
        }
        return $this->dataTraverse($Data, $Path, $AllowNonScalar, $AllowMethodCalls);
    }

    /**
     * Used to redact sensitive properties from an object's dump.
     *
     * @return array An object's dumped properties.
     */
    public function __debugInfo(): array
    {
        /** Casting includes private properties declared by child classes. */
        $Properties = (array)$this;

        /** Attributes available as of PHP >= 8. Properties returned as is for older PHP versions. */
        if (!\class_exists('\ReflectionProperty') || !\method_exists('\ReflectionProperty', 'getAttributes')) {
            return $Properties;
        }

        foreach ($Properties as $Property => &$Value) {
            /** Private and protected property names are prefixed by "\0Class\0" and "\0*\0". */
            $Parts = \explode("\0", (string)$Property);
            $Name = \end($Parts);
            $Class = (\count($Parts) === 3 && $Parts[1] !== '*') ? $Parts[1] : $this;
            $Reflection = new \ReflectionProperty($Class, $Name);
            foreach ($Reflection->getAttributes(Context::class) as $Attribute) {
                if (!empty($Attribute->getArguments()['Sensitive'])) {
                    $Value = $Attribute->newInstance();
                }
            }
        }
        unset($Value);
        return $Properties;
    }
}
