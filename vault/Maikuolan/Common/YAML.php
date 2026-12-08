<?php
/**
 * YAML handler (last modified: 2026.12.08).
 *
 * This file is a part of the "common classes package", utilised by a number of
 * packages and projects, including CIDRAM and phpMussel.
 * @link https://github.com/Maikuolan/Common
 *
 * License: GNU/GPLv2
 * @see LICENSE.txt
 *
 * "COMMON CLASSES PACKAGE" COPYRIGHT 2019 and beyond by Caleb Mazalevskis.
 * *This particular class*, COPYRIGHT 2016 and beyond by Caleb Mazalevskis.
 *
 * Note: Some parts of the YAML specification aren't supported by this class.
 * See the included documentation for more information.
 */

namespace Maikuolan\Common;

class YAML extends CommonAbstract implements \Countable
{
    /**
     * @var array An array to contain all the data processed by the handler.
     */
    public $Data = [];

    /**
     * @var array Used as a data source for inline variables.
     */
    public $Refs = [];

    /**
     * @var string Default indent to use when reconstructing YAML data.
     */
    public $Indent = ' ';

    /**
     * @var string Last indent used when processing YAML data.
     */
    public $LastIndent = '';

    /**
     * @var string Captured header comments from the YAML data.
     */
    public $CapturedHeader = '';

    /**
     * @var int Single line to folded multi-line string length limit.
     */
    public $FoldedAt = 120;

    /**
     * @var array Used to cache any anchors found in the document.
     * @link https://yaml.org/spec/1.2.2/#692-node-anchors
     */
    public $Anchors = [];

    /**
     * @var bool Whether to escape according to the YAML specification.
     * @link https://yaml.org/spec/1.2.2/#57-escaped-characters
     */
    public $EscapeBySpec = false;

    /**
     * @var string The preferred style of quotes to use for strings.
     */
    public $Quotes = '"';

    /**
     * @var string Which PHP string functions tag coercion can leverage.
     */
    public $AllowedStringTagsPattern = '~^(?:addslashes|bin2hex|hex2bin|html(?:_entity_decode|entities|specialchars(?:_decode)?)|lcfirst|nl2br|quotemeta|str(?:_rot13|_shuffle|ip(?:_tags|c?slashes)|len|rev|tolower|toupper)|ucfirst|ucwords)$~';

    /**
     * @var string Which numeric PHP functions tag coercion can leverage.
     */
    public $AllowedNumericTagsPattern = '~^(?:abs|ceil|floor|round)$~';

    /**
     * @var string Which integer PHP functions tag coercion can leverage.
     */
    public $AllowedIntegerTagsPattern = '~^dec(?:bin|hex|oct)$~';

    /**
     * @var string Which float PHP functions tag coercion can leverage.
     */
    public $AllowedFloatTagsPattern = '~^(?:a?(?:cos|sin|tan)h?|deg2rad|exp(?:m1)?|floor|log1[0p]|rad2deg|round|sqrt)$~';

    /**
     * @var int The depth at which flows will be rebuilt.
     */
    public $FlowRebuildDepth = 32;

    /**
     * @var bool Whether to quote keys.
     */
    public $QuoteKeys = false;

    /**
     * @var bool Whether to allow object unserialisation. True will allow the
     *      instance to use PHP's unserialize() function to process data tagged
     *      with !php/object. False will disallow it. For security reasons,
     *      allowing it should be avoided except where absolutely necessary,
     *      and where allowed, untrusted user input should never be processed.
     */
    public $AllowObjectUnserialize = false;

    /**
     * @var bool Whether to allow object serialisation. True will allow the
     *      reconstruct method to use PHP's serialize() function to derive
     *      strings from objects when reconstructing data, tagging them with
     *      !php/object.
     */
    public $AllowObjectSerialize = false;

    /**
     * @var array Anchors defined by block nodes, whose stored values are already resolved.
     */
    private $BlockAnchors = [];

    /**
     * @var string The name of an anchor awaiting the node of the last processed line.
     */
    private $LastAnchor = '';

    /**
     * @var bool Whether to resolve timestamps to DateTimeImmutable objects.
     * @link https://yaml.org/type/timestamp.html
     */
    public $ResolveTimestamps = false;

    /**
     * @var bool Whether to render multi-line values.
     */
    private $MultiLine = false;

    /**
     * @var bool Whether to render folded multi-line values.
     */
    private $MultiLineFolded = false;

    /**
     * @var bool Whether to render as an entity.
     */
    private $Entity = false;

    /**
     * @var bool Whether a non-compact flow switch has occurred and the type.
     */
    private $FlowSwitchTo = '';

    /**
     * @var bool Whether the line is the child of a block sequence.
     */
    private $IsBlockSeqChild = false;

    /**
     * @var string Whether to use chomping for the current multi-line block.
     */
    private $Chomp = '';

    /**
     * @var int Explicit indentation indicator of the current multi-line block (0 when there isn't one).
     */
    private $BlockIndent = 0;

    /**
     * @var array Used to determine which anchors have been reconstructed.
     */
    private $AnchorsDone = [];

    /**
     * @var bool Whether to try reconstructing anchors during reconstruction.
     */
    private $DoWithAnchors = false;

    /**
     * @var string Encoding used by the most recent process input.
     */
    private $LastInputEncoding = '';

    /**
     * @var \Maikuolan\Common\Demojibakefier Used to support various encodings.
     */
    private $Demojibakefier = null;

    /**
     * @var string Used for coercing blocks.
     */
    private $LastResolvedTag = '';

    /**
     * Can optionally begin processing data as soon as the object is
     * instantiated, or just instantiate first, and manually make any needed
     * calls afterwards if preferred.
     *
     * @param string $In The data to process.
     * @return void
     */
    public function __construct(string $In = '')
    {
        if (\class_exists('\Maikuolan\Common\Demojibakefier')) {
            $this->Demojibakefier = new \Maikuolan\Common\Demojibakefier();
        }
        if ($In !== '') {
            $this->process($In, $this->Data, 0, true);
        }
    }

    /**
     * PHP's magic "__toString" method to act as an alias for "reconstruct".
     *
     * @return string
     */
    public function __toString(): string
    {
        return $this->reconstruct($this->Data);
    }

    /**
     * Process YAML data.
     *
     * @param string $In The data to be processed.
     * @param array $Arr Where to store the processed data.
     * @param int $Depth Tab depth (inherited through recursion; ignore it).
     * @param bool $Refs Whether to set refs for inline variables.
     * @return bool True when entire process completes successfully. False to exit early.
     */
    public function process(string $In, array &$Arr, int $Depth = 0, bool $Refs = false): bool
    {
        /** Assign refs array for inline variables. */
        if ($Refs) {
            $this->Refs = &$Arr;
        }

        /** Things to do at the beginning of the process execution. */
        if ($Depth === 0) {
            $this->MultiLine = false;
            $this->MultiLineFolded = false;
            $this->LastIndent = '';
            $this->CapturedHeader = '';
            $Captured = [];

            /** Support various encodings. */
            if ($this->Demojibakefier !== null) {
                /**
                 * Attempt to determine input encoding.
                 * @link https://yaml.org/spec/1.2.2/#52-character-encodings
                 */
                if (\preg_match('~^\0\0(?:\0|\xFE\xFF)~', $In)) {
                    $In = \substr($In, 4);
                    $this->LastInputEncoding = 'UTF-32BE';
                } elseif (\preg_match('~^(?:\xFF\xFE|.\0)\0\0~', $In)) {
                    $In = \substr($In, 4);
                    $this->LastInputEncoding = 'UTF-32LE';
                } elseif (\preg_match('~^(?:\xFE\xFF|\0)~', $In)) {
                    $In = \substr($In, 2);
                    $this->LastInputEncoding = 'UTF-16BE';
                } elseif (\preg_match('~^(?:\xFF\xFE|.\0)~', $In)) {
                    $In = \substr($In, 2);
                    $this->LastInputEncoding = 'UTF-16LE';
                } else {
                    if (\substr($In, 0, 3) === "\xEF\xBB\xBF") {
                        $In = \substr($In, 3);
                    }
                    $this->LastInputEncoding = 'UTF-8';
                }

                /** Fail if non-compliant. */
                if (!$this->Demojibakefier->checkConformity($In, $this->LastInputEncoding)) {
                    return false;
                }

                /** Attempt to normalise encoding if not already UTF-8. */
                if ($this->LastInputEncoding !== 'UTF-8') {
                    /** Suppress errors to avoid potentially flooding logs. */
                    \set_error_handler(function ($errno) {
                        return;
                    });

                    $Attempt = \iconv($this->LastInputEncoding, 'UTF-8', $In);
                    if (
                        $Attempt === false ||
                        !$this->Demojibakefier->checkConformity($Attempt, 'UTF-8') ||
                        \strcmp(\iconv('UTF-8', $this->LastInputEncoding, $Attempt), $In) !== 0
                    ) {
                        return false;
                    }
                    $In = $Attempt;

                    /** We're done.. Restore the error handler. */
                    \restore_error_handler();
                }
            }

            /** Attempt to capture header comments. */
            if (\preg_match('~^(##\\\\(?:\n#[^\n]*)+\n##/\n\n|(?:#[^\n]*\n)+\n)~m', $In, $Captured)) {
                $this->CapturedHeader = $Captured[0];
            }
        }

        $In = \str_replace("\r", '', $Depth === 0 ? \trim($In) : $In);
        $Key = '';
        $Value = '';
        $SendTo = '';

        /** In case of processing JSON data, or YAML data contained entirely by flow collections. */
        foreach ([['[', ']'], ['{', '}']] as $Braces) {
            if (\substr($In, 0, 1) === $Braces[0] && \substr($In, -1) === $Braces[1]) {
                return $this->flowControl($In, $Arr, $Braces[0]);
            }
        }

        $TabLen = 0;
        $SoL = 0;
        $MayIndentlessSeq = false;
        $InIndentlessSeq = false;
        $ThisBlockAnchor = '';

        /** Continues until there aren't any new lines to process remaining. */
        while ($SoL !== false) {
            /** @var int|false End position of the current line. */
            $EoL = \strpos($In, "\n", $SoL);

            /** @var string The current line. */
            $ThisLine = ($EoL === false) ? \substr($In, $SoL) : \substr($In, $SoL, $EoL - $SoL);

            /** @var int|false Start position of the next line. */
            $SoL = ($EoL === false) ? false : $EoL + 1;

            /**
             * Strip comments and whitespace. The content of multi-line blocks
             * is left as is (apart from trailing whitespace).
             */
            if ($this->MultiLine || $this->MultiLineFolded) {
                $RawTab = \strspn($ThisLine, " \t");
                $InBlockContent = $RawTab > $Depth && $RawTab < \strlen($ThisLine);
            } else {
                $InBlockContent = false;
            }
            if (!($ThisLine = \rtrim($InBlockContent ? $ThisLine : $this->stripComment($ThisLine)))) {
                /** Line preservation for multi-line and folded blocks. .*/
                if (($this->MultiLine || $this->MultiLineFolded) && \strlen($SendTo)) {
                    $SendTo .= "\n";
                }

                /** Skip ahead if line is empty. */
                continue;
            }

            $ThisTab = 0;

            /** Determine the indent of the current line. */
            while (($Chr = \substr($ThisLine, $ThisTab, 1)) && ($Chr === ' ' || $Chr === "\t")) {
                $ThisTab++;
            }

            /** Used for reconstruction. */
            if ($this->LastIndent === '') {
                $this->LastIndent = \str_repeat(\substr($ThisLine, 0, 1), $ThisTab);
            }

            /**
             * A block sequence may have the same indentation as its parent
             * mapping key. It's gathered with one extra level of indentation.
             * @link https://yaml.org/spec/1.2.2/#821-block-sequences
             */
            if ($MayIndentlessSeq || $InIndentlessSeq) {
                $IsEntry = $ThisTab === $Depth && \preg_match('~^-(?:[ \t]|$)~', \substr($ThisLine, $ThisTab));
                if ($MayIndentlessSeq) {
                    $InIndentlessSeq = $IsEntry;
                    $MayIndentlessSeq = false;
                } elseif ($ThisTab <= $Depth) {
                    $InIndentlessSeq = $IsEntry;
                }
                if ($InIndentlessSeq) {
                    $ThisLine = ' ' . $ThisLine;
                    $ThisTab++;
                    if ($IsEntry) {
                        $TabLen = $ThisTab;
                    }
                }
            }

            /**
             * Data indented further than the current depth can be gathered to
             * be processed recursively (e.g., sequences, multi-line data, etc).
             */
            if ($ThisTab > $Depth) {
                if ($TabLen === 0) {
                    $TabLen = $ThisTab;
                }
                if (!$this->MultiLine && !$this->MultiLineFolded) {
                    $SendTo .= $ThisLine . "\n";
                } else {
                    if ($SendTo) {
                        if ($this->MultiLine) {
                            $SendTo .= "\n";
                        } elseif (\substr($ThisLine, $this->BlockIndent > 0 ? $Depth + $this->BlockIndent : $TabLen, 1) !== ' ' && \substr($SendTo, -1) !== ' ') {
                            $SendTo .= ' ';
                        }
                    }
                    $SendTo .= \substr($ThisLine, $this->BlockIndent > 0 ? $Depth + $this->BlockIndent : $TabLen);
                }
                continue;
            }

            /** Final byte in current line. */
            $FinalByte = \substr($ThisLine, -1, 1);

            /** Detect entities. */
            $IsEntityEnd = $this->Entity && $SendTo !== '' && \strlen($ThisLine) === $TabLen && $FinalByte === ')';
            $this->Entity = false;

            /** Detect flow switch. */
            if ($IsFlowSwitchEnd = $FinalByte === $this->FlowSwitchTo && $SendTo !== '' && \strlen($ThisLine) === $TabLen && \is_string($Arr[$Key]) && \strlen($Arr[$Key]) === 1) {
                $SendTo = $Arr[$Key] . $SendTo . $ThisLine;
            }
            $this->FlowSwitchTo = '';

            /**
             * Data indentation less than the current depth should be
             * impossible. It could suggest bad data, or an error, so we'll
             * exit here immediately.
             */
            if ($ThisTab < $Depth) {
                return false;
            }

            /** Process here any data gathered to be processed recursively. */
            if ($SendTo) {
                /** Guard. */
                if (!isset($Key) || ($Key !== 0 && $Key !== '' && empty($Key))) {
                    return false;
                }

                $Success = true;
                if (!$this->MultiLine && !$this->MultiLineFolded) {
                    if (!isset($Arr[$Key])) {
                        $Arr[$Key] = [];
                    }
                    if (!\is_array($Arr[$Key])) {
                        if ($this->IsBlockSeqChild) {
                            $Arr[$Key] = [$Arr[$Key]];
                        } else {
                            $Arr[$Key] = [];
                        }
                    }
                    if (!$IsEntityEnd && isset($ThisBlockTag) && $ThisBlockTag === 'lazy' && \class_exists('\Maikuolan\Common\LazyArray')) {
                        $Arr[$Key] = new \Maikuolan\Common\LazyArray(function ($Data) use ($TabLen): array {
                            $Arr = [];
                            $this->process($Data, $Arr, $TabLen);
                            return $Arr;
                        }, \preg_replace('~\n$~m', '', $SendTo));
                    } else {
                        $Success = $this->process(\preg_replace('~\n$~m', '', $SendTo), $Arr[$Key], $TabLen);
                        if ($IsEntityEnd) {
                            $Hydrate = $Arr[$Key];
                            $Arr[$Key] = new \stdClass();
                            foreach ($Hydrate as $EnKey => $EnValue) {
                                $Arr[$Key]->{$EnKey} = $EnValue;
                            }
                        }
                    }
                } else {
                    $this->tryStringDataTraverseByRef($SendTo);
                    if ($this->Chomp === '-') {
                        $SendTo = \preg_replace('~[\r\n]+$~m', '', $SendTo);
                    } elseif ($this->Chomp === '') {
                        $SendTo = \preg_replace('~([\r\n])[\r\n]+$~m', '\1', $SendTo);
                    }
                    $Arr[$Key] = $SendTo;
                }
                $HasMerged = false;
                if (isset($ThisBlockTag) && $ThisBlockTag !== '') {
                    if ($ThisBlockTag === '!merge' && \is_array($Arr[$Key])) {
                        $MergeData = $Arr[$Key];
                        unset($Arr[$Key]);
                        $Arr += $this->merge($MergeData);
                        $HasMerged = true;
                    } else {
                        $Arr[$Key] = $this->coerce($Arr[$Key], false, $ThisBlockTag);
                    }
                }
                if (!$HasMerged && $Key === '<<' && \is_array($Arr[$Key])) {
                    $MergeData = $Arr[$Key];
                    unset($Arr[$Key]);
                    $Arr += $this->merge($MergeData);
                }
                if (!$Success) {
                    return false;
                }
                $SendTo = '';
            }

            /** The node of any pending anchor is now complete. */
            $this->setBlockAnchor($ThisBlockAnchor, $Key, $Arr);

            if ($IsEntityEnd || $IsFlowSwitchEnd) {
                continue;
            }

            /**
             * A mapping beginning on the same line as a sequence entry, and
             * continuing on further lines, is processed as a nested node.
             */
            $Nested = '';
            if (
                !$this->MultiLine &&
                !$this->MultiLineFolded &&
                \preg_match('~^([ \t]*-[ \t]+)((?:"[^"]*"|\'[^\']*\'|[^\s\[\]{}"\'&*!|>#?-][^#]*?):(?:[ \t].*)?)$~', $ThisLine, $Compact)
            ) {
                $Column = \strlen($Compact[1]);
                $NextTab = ($SoL !== false && \preg_match('~\G(?:[ \t]*(?:#[^\n]*)?\n)*([ \t]*)[^ \t\n#]~', $In, $Next, 0, $SoL)) ? \strlen($Next[1]) : 0;
                if ($NextTab > $ThisTab || \preg_match('~(?::|: +[\[{].*[\]}])$~', $Compact[2])) {
                    $Nested = \str_repeat(' ', $Column) . $Compact[2] . "\n";
                    $ThisLine = \substr($ThisLine, 0, $ThisTab) . '-';
                }
            }

            /** Process the current line of the data at the current depth. */
            if (!$this->processLine($ThisLine, $ThisTab, $Key, $Value, $Arr)) {
                return false;
            }

            /** Needed for non-scalar coercion (sequences, merges, etc). */
            $ThisBlockTag = $this->LastResolvedTag;
            $ThisBlockAnchor = $this->LastAnchor;

            if ($Nested !== '') {
                $SendTo = $Nested;
                $TabLen = $Column;
                continue;
            }

            /** Whether a block sequence at this same indentation may follow. */
            $MayIndentlessSeq = !\preg_match('~^[ \t]*-(?:[ \t]|$)~', $ThisLine) && \preg_match('~:(?:[ \t]+![^ \t]+)?$~', $ThisLine);
        }

        $Success = true;

        /** Needed for processing any remaining data. */
        if ($SendTo) {
            if (!$this->MultiLine && !$this->MultiLineFolded) {
                if (!isset($Arr[$Key])) {
                    $Arr[$Key] = [];
                }
                if (!\is_array($Arr[$Key])) {
                    if ($this->IsBlockSeqChild) {
                        $Arr[$Key] = [$Arr[$Key]];
                    } else {
                        $Arr[$Key] = [];
                    }
                }
                if (!$IsEntityEnd && isset($ThisBlockTag) && $ThisBlockTag === 'lazy' && \class_exists('\Maikuolan\Common\LazyArray')) {
                    $Arr[$Key] = new \Maikuolan\Common\LazyArray(function ($Data) use ($TabLen): array {
                        $Arr = [];
                        $this->process($Data, $Arr, $TabLen);
                        return $Arr;
                    }, \preg_replace('~\n$~m', '', $SendTo));
                } else {
                    $Success = $this->process(\preg_replace('~\n$~m', '', $SendTo), $Arr[$Key], $TabLen);
                    if ($IsEntityEnd) {
                        $Hydrate = $Arr[$Key];
                        $Arr[$Key] = new \stdClass();
                        foreach ($Hydrate as $EnKey => $EnValue) {
                            $Arr[$Key]->{$EnKey} = $EnValue;
                        }
                    }
                }
            } else {
                $this->tryStringDataTraverseByRef($SendTo);
                if ($this->Chomp === '-') {
                    $SendTo = \preg_replace('~[\r\n]+$~m', '', $SendTo);
                } elseif ($this->Chomp === '') {
                    $SendTo = \preg_replace('~([\r\n])[\r\n]+$~m', '\1', $SendTo);
                }
                $Arr[$Key] = $SendTo;
            }
            $HasMerged = false;
            if (isset($ThisBlockTag) && $ThisBlockTag !== '') {
                if ($ThisBlockTag === '!merge' && \is_array($Arr[$Key])) {
                    $MergeData = $Arr[$Key];
                    unset($Arr[$Key]);
                    $Arr += $this->merge($MergeData);
                    $HasMerged = true;
                } else {
                    $Arr[$Key] = $this->coerce($Arr[$Key], false, $ThisBlockTag);
                }
            }
            if (!$HasMerged && $Key === '<<' && \is_array($Arr[$Key])) {
                $MergeData = $Arr[$Key];
                unset($Arr[$Key]);
                $Arr += $this->merge($MergeData);
            }
        }

        $this->setBlockAnchor($ThisBlockAnchor, $Key, $Arr);

        /** Exit. */
        return $Success;
    }

    /**
     * Reconstruct YAML.
     *
     * @param array $Arr The array to reconstruct from.
     * @param bool $UseCaptured Whether to use captured values.
     * @param bool $DoWithAnchors Whether to try reconstructing anchors.
     * @return string The reconstructed YAML.
     */
    public function reconstruct(array $Arr, bool $UseCaptured = false, bool $DoWithAnchors = false): string
    {
        $Out = '';
        $this->DoWithAnchors = (\count($this->Anchors) && $DoWithAnchors);
        if ($UseCaptured) {
            if ($this->LastIndent !== '') {
                $this->Indent = $this->LastIndent;
            }
            if ($this->CapturedHeader !== '') {
                $Out .= $this->CapturedHeader;
            }
        }
        $this->processInner($Arr, $Out);
        $this->AnchorsDone = [];
        $this->DoWithAnchors = false;
        return $Out;
    }

    /**
     * Attempt string data path traverse by reference.
     *
     * @param mixed $Data The data to traverse.
     * @return void
     */
    public function tryStringDataTraverseByRef(&$Data): void
    {
        if (
            empty($this->Refs) ||
            !\is_string($Data) ||
            !\preg_match_all('~\{\{ ?([^\r\n{}]+) ?\}\}~', $Data, $VarMatches) ||
            !isset($VarMatches[0][0], $VarMatches[1][0])
        ) {
            return;
        }
        $MatchCount = \count($VarMatches[0]);
        for ($Index = 0; $Index < $MatchCount; $Index++) {
            if (($Extracted = $this->dataTraverse($this->Refs, $VarMatches[1][$Index])) && \is_string($Extracted)) {
                $Data = \str_replace($VarMatches[0][$Index], $Extracted, $Data);
            }
        }
    }

    /**
     * Count processed data.
     *
     * @return int The number of elements in the processed data array.
     */
    public function count(): int
    {
        return \count($this->Data);
    }

    /**
     * Get the scalar value of a node, which for a mapping with a "=" key is
     * the value of that key.
     * @link https://yaml.org/type/value.html
     *
     * @param mixed $Node The node.
     * @return mixed The default value, or the node itself.
     */
    public function defaultValue($Node)
    {
        return \is_array($Node) && \array_key_exists('=', $Node) ? $Node['='] : $Node;
    }

    /**
     * Convert a string to a timestamp if it matches the YAML timestamp type.
     * @link https://yaml.org/type/timestamp.html
     *
     * @param string $In The string.
     * @return \DateTimeImmutable|null The timestamp, or null if not a valid timestamp.
     */
    private function toTimestamp(string $In): ?\DateTimeImmutable
    {
        if (!\preg_match(
            '~^(\d{4})-(\d\d?)-(\d\d?)(?:(?:[Tt]|[ \t]+)(\d\d?):(\d\d):(\d\d)(\.\d*)?(?:[ \t]*(Z|[-+]\d\d?(?::\d\d)?))?)?$~D',
            $In,
            $M
        )) {
            return null;
        }

        /** The relaxed month and day forms are only permitted with a time. */
        if (!isset($M[4]) && \strlen($In) !== 10) {
            return null;
        }
        $Hour = (int)($M[4] ?? 0);
        $Minute = (int)($M[5] ?? 0);
        $Second = (int)($M[6] ?? 0);
        if (!\checkdate((int)$M[2], (int)$M[3], (int)$M[1]) || $Hour > 23 || $Minute > 59 || $Second > 59) {
            return null;
        }
        $Zone = $M[8] ?? 'Z';
        if ($Zone === 'Z') {
            $Zone = '+00:00';
        } else {
            $Parts = \explode(':', \substr($Zone, 1));
            $Zone = \sprintf('%s%02d:%02d', $Zone[0], $Parts[0], $Parts[1] ?? 0);
        }
        $Fraction = \str_pad(\substr($M[7] ?? '', 1, 6), 6, '0');
        $Out = \DateTimeImmutable::createFromFormat(
            'Y-m-d H:i:s.u P',
            \sprintf('%04d-%02d-%02d %02d:%02d:%02d.%s %s', $M[1], $M[2], $M[3], $Hour, $Minute, $Second, $Fraction, $Zone)
        );
        return $Out === false ? null : $Out;
    }

    /**
     * Normalises the values defined by the processLine method.
     *
     * @param string $Value The value to be normalised.
     * @param bool $EnforceScalar Whether to enforce using scalar data.
     * @return void
     */
    private function normaliseValue(string &$Value, bool $EnforceScalar = false): void
    {
        /** Avoid mistyping due to excess whitespace. */
        $Value = \trim($Value);

        /** Resolve tags. */
        if (\preg_match('~^!([!/\dA-Za-z_:,-]+)(?: (.+))?$~', $Value, $Resolved)) {
            $Tag = \strtolower($Resolved[1]);
            if (!$EnforceScalar) {
                $this->LastResolvedTag = $Tag;
            }
            $Value = $Resolved[2] ?? '';
            if ($Value === '|' || $Value === '') {
                return;
            }
        } else {
            $Tag = '';
        }

        /** Not executed for keys. */
        if (!$EnforceScalar) {
            /** Check for anchors and populate if necessary. */
            $AnchorMatches = [];
            if (
                \preg_match('~^&([\dA-Za-z_.-]+) +(.*)$~', $Value, $AnchorMatches) &&
                isset($AnchorMatches[1], $AnchorMatches[2])
            ) {
                $Value = $AnchorMatches[2];
                $this->Anchors[$AnchorMatches[1]] = $Value;
                unset($this->BlockAnchors[$AnchorMatches[1]]);
            } elseif (
                \preg_match('~^\*([\dA-Za-z_.-]+)$~', $Value, $AnchorMatches) &&
                \array_key_exists($AnchorMatches[1], $this->Anchors)
            ) {
                $Value = $this->Anchors[$AnchorMatches[1]];
                if (isset($this->BlockAnchors[$AnchorMatches[1]])) {
                    if ($Tag !== '') {
                        $Value = $this->coerce($Value, $EnforceScalar, $Tag);
                    }
                    return;
                }
            }

            /** Check for inline variables. */
            $this->tryStringDataTraverseByRef($Value);

            /** In case of processing JSON data or flow collections. */
            foreach ([['[', ']'], ['{', '}']] as $Braces) {
                if (\substr($Value, 0, 1) === $Braces[0] && \substr($Value, -1) === $Braces[1]) {
                    $NewArr = [];
                    $this->flowControl($Value, $NewArr, $Braces[0]);
                    $Value = $NewArr;
                    if ($Tag !== '') {
                        $Value = $this->coerce($Value, $EnforceScalar, $Tag);
                    }
                    return;
                }
            }
        }

        $ValueLen = \strlen($Value);

        /** Check for string quotes. */
        foreach ([
            ['"', '"', 1],
            ["'", "'", 1],
            ['`', '`', 1],
            ["\x91", "\x92", 1],
            ["\x93", "\x94", 1],
            ["\xE2\x80\x98", "\xE2\x80\x99", 3],
            ["\xE2\x80\x9C", "\xE2\x80\x9D", 3]
        ] as $Wrapper) {
            if (\substr($Value, 0, $Wrapper[2]) === $Wrapper[0] && \substr($Value, $ValueLen - $Wrapper[2]) === $Wrapper[1]) {
                $Value = \substr($Value, $Wrapper[2], $ValueLen - ($Wrapper[2] * 2));
                $Value = $this->unescape($Value, $Wrapper[0]);
                if ($Tag !== '') {
                    $Value = $this->coerce($Value, $EnforceScalar, $Tag);
                }
                return;
            }
        }

        /** Executed only for keys. */
        if ($EnforceScalar) {
            $Value = \trim($Value);
            if ($Tag !== '') {
                $Value = $this->coerce($Value, $EnforceScalar, $Tag);
            } elseif (\preg_match('~^\d+$~', $Value)) {
                $Value = (int)$Value;
            }
            return;
        }

        if ($Tag !== '') {
            $Value = $this->coerce($Value, $EnforceScalar, $Tag);
            return;
        }

        if ($this->ResolveTimestamps && ($Time = $this->toTimestamp($Value)) !== null) {
            $Value = $Time;
            return;
        }

        $ValueLow = \strtolower($Value);
        if ($ValueLow === 'true' || $ValueLow === 'on' || $ValueLow === 'y' || $ValueLow === 'yes' || $Value === '+') {
            $Value = true;
        } elseif ($ValueLow === 'false' || $ValueLow === 'n' || $ValueLow === 'no' || $ValueLow === 'off' || $Value === '-' || $ValueLen === 0) {
            $Value = false;
        } elseif ($ValueLow === 'null' || $Value === '~') {
            $Value = null;
        } elseif ($ValueLow === '.inf' || $ValueLow === '+.inf') {
            $Value = INF;
        } elseif ($ValueLow === '-.inf') {
            $Value = -INF;
        } elseif ($ValueLow === '.nan') {
            $Value = NAN;
        } elseif (\preg_match('~^0x[\dA-Fa-f]+$~', $Value)) {
            $Value = \hexdec(\str_replace('_', '', \substr($Value, 2)));
        } elseif (\preg_match('~^0o[0-7]+$~', $Value)) {
            $Value = \octdec(\str_replace('_', '', \substr($Value, 2)));
        } elseif (\preg_match('~^0b[01]+$~', $Value)) {
            $Value = \bindec(\str_replace('_', '', \substr($Value, 2)));
        } elseif (\preg_match('~^[-+]?\d+$~', $Value)) {
            $Value = (int)$Value;
        } elseif (\preg_match('~^[-+]?(?:\d+\.\d+|\d+(?:\.\d+)?[Ee][-+]\d+)$~', $Value)) {
            $Value = (float)\str_replace('_', '', $Value);
        }
    }

    /**
     * Populate an anchor belonging to a block node, once that node is complete.
     *
     * @param string $Name The anchor's name (reset by this method).
     * @param string|int $Key The key of the node.
     * @param array $Arr Where the node is stored.
     * @return void
     */
    private function setBlockAnchor(string &$Name, $Key, array $Arr): void
    {
        if ($Name === '') {
            return;
        }
        $this->Anchors[$Name] = $Arr[$Key] ?? null;
        $this->BlockAnchors[$Name] = true;
        $Name = '';
    }

    /**
     * Strips a comment from a line. A "#" only begins a comment when it
     * follows whitespace (or begins the line), and not when it's inside of a
     * quoted scalar or key.
     * @link https://yaml.org/spec/1.2.2/#69-comments
     *
     * @param string $Line The line.
     * @return string The line without any comment.
     */
    private function stripComment(string $Line): string
    {
        if (\strpos($Line, '#') === false) {
            return $Line;
        }
        $Len = \strlen($Line);
        $Quote = '';
        for ($Pos = 0; $Pos < $Len; $Pos++) {
            $Chr = $Line[$Pos];
            if ($Quote === '"') {
                if ($Chr === '\\') {
                    $Pos++;
                } elseif ($Chr === '"') {
                    $Quote = '';
                }
                continue;
            }
            if ($Quote === "'") {
                if ($Chr === "'") {
                    if ($Pos + 1 < $Len && $Line[$Pos + 1] === "'") {
                        $Pos++;
                    } else {
                        $Quote = '';
                    }
                }
                continue;
            }
            if ($Chr === '"' || $Chr === "'") {
                /** Whether this quote begins a quoted scalar (and isn't, e.g., an apostrophe in a plain scalar). */
                $Before = \rtrim(\substr($Line, 0, $Pos));
                $Prev = \substr($Before, -1);
                $Spaced = \strlen($Before) < $Pos;
                if (
                    $Before === '' ||
                    $Prev === '[' || $Prev === '{' || $Prev === ',' ||
                    ($Spaced && ($Prev === ':' || $Prev === '-' || $Prev === '?')) ||
                    ($Spaced && \preg_match('~(?:^|[ \t])[!&][^ \t]*$~', $Before))
                ) {
                    $Quote = $Chr;
                }
                continue;
            }
            if ($Chr === '#' && ($Pos === 0 || $Line[$Pos - 1] === ' ' || $Line[$Pos - 1] === "\t")) {
                return \substr($Line, 0, $Pos);
            }
        }
        return $Line;
    }

    /**
     * Finds the colon ending a quoted key (e.g., `"foo: bar": baz`), which
     * can't be found by looking for the first ": ", because the key itself may
     * contain ": ".
     *
     * @param string $Line The line.
     * @param int $Start Where the key begins.
     * @return int|null The position of the colon; Null if the line doesn't begin with a quoted key.
     */
    private function quotedKeyEnd(string $Line, int $Start): ?int
    {
        $Quote = \substr($Line, $Start, 1);
        if ($Quote !== '"' && $Quote !== "'") {
            return null;
        }
        $Len = \strlen($Line);
        for ($Pos = $Start + 1; $Pos < $Len; $Pos++) {
            $Chr = $Line[$Pos];
            if ($Quote === '"' && $Chr === '\\') {
                $Pos++;
            } elseif ($Chr === $Quote) {
                if ($Quote === "'" && $Pos + 1 < $Len && $Line[$Pos + 1] === "'") {
                    $Pos++;
                    continue;
                }
                $Pos++;
                while ($Pos < $Len && ($Line[$Pos] === ' ' || $Line[$Pos] === "\t")) {
                    $Pos++;
                }
                if ($Pos < $Len && $Line[$Pos] === ':' && ($Pos + 1 === $Len || $Line[$Pos + 1] === ' ' || $Line[$Pos + 1] === "\t")) {
                    return $Pos;
                }
                return null;
            }
        }
        return null;
    }

    /**
     * Process a single line of YAML input.
     *
     * @param string $ThisLine The line to be processed.
     * @param int $ThisTab The size of the line indentation.
     * @param string|int $Key Line key.
     * @param string|int|bool $Value Line value.
     * @param array $Arr Where to store the data.
     * @return bool True when entire process completes successfully. False to exit early.
     */
    private function processLine(string &$ThisLine, int &$ThisTab, &$Key, &$Value, array &$Arr): bool
    {
        /** Reset last resolved tag. */
        $this->LastResolvedTag = '';

        $this->IsBlockSeqChild = false;

        /** A quoted key may itself contain ": ". */
        $QuotedKeyEnd = $this->quotedKeyEnd($ThisLine, $ThisTab);

        /** Detach anchors belonging to nodes which begin on later lines. */
        $this->LastAnchor = '';
        if (\preg_match(
            '~^([ \t]*(?:-|(?:- +)?(?:"[^"]*"|\'[^\']*\'|[^"\'\[{](?:(?!: ).)*?):))((?: +![^ ]+)?) +&([\dA-Za-z_.-]+)((?: +![^ ]+)?(?: +[|>][+-]?)?)$~',
            $ThisLine,
            $Detach
        )) {
            $this->LastAnchor = $Detach[3];
            $ThisLine = $Detach[1] . $Detach[2] . $Detach[4];
        }

        if ($ThisLine === '---') {
            $Key = '---';
            $Value = null;
            $Arr[$Key] = $Value;
        } elseif ($ThisLine === '...') {
            $Key = '...';
            $Value = null;
            $Arr[$Key] = $Value;
        } elseif ((\substr($ThisLine, -1) === ':' || \substr($ThisLine, -1) === '(') && ($QuotedKeyEnd === null ? \strpos($ThisLine, ': ') === false : $QuotedKeyEnd === \strlen($ThisLine) - 1)) {
            $Key = \substr($ThisLine, $ThisTab, -1);
            $this->normaliseValue($Key, true);
            if (!isset($Arr[$Key])) {
                $Arr[$Key] = null;
            }
            $Value = null;
            if (\substr($ThisLine, -1) === '(') {
                $this->Entity = true;
            }
        } elseif (\substr($ThisLine, $ThisTab, 2) === '? ') {
            $Key = \substr($ThisLine, $ThisTab + 2);
            $this->normaliseValue($Key, true);
            $Value = null;
            $Arr[$Key] = null;
        } elseif (\substr($ThisLine, $ThisTab, 2) === '- ') {
            $Value = \substr($ThisLine, $ThisTab + 2);
            if (\strpos($Value, ': ') !== false && \substr($Value, 0, 1) !== '{' && \substr($Value, -1) !== '}' && !(\substr($Value, 0, 1) === '"' && \substr($Value, -1) === '"' && \strpos($Value, '": "') === false)) {
                $Value = '{' . $Value . '}';
            }
            $ValueLen = \strlen($Value);
            $this->normaliseValue($Value);
            if ($ValueLen > 0) {
                if ($this->LastResolvedTag === '!merge' && \is_array($Value)) {
                    $Arr += $this->merge($Value);
                } else {
                    $Arr[] = $Value;
                }
            }
            $Key = $this->arrayKeyLast($Arr);
            $this->IsBlockSeqChild = true;
        } elseif (\substr($ThisLine, $ThisTab) === '-') {
            $Value = null;
            $Arr[] = $Value;
            $Key = $this->arrayKeyLast($Arr);
            $this->IsBlockSeqChild = true;
        } elseif (($DelPos = ($QuotedKeyEnd ?? \strpos($ThisLine, ': '))) !== false) {
            $Key = \substr($ThisLine, $ThisTab, $DelPos - $ThisTab);
            $InlineEntity = false;
            if (\substr($Key, 0, 1) === '[' && \substr($Key, -1) === ']') {
                $TryList = [];
                $this->flowControl($Key, $TryList, '[', true);
                $TryListCount = \count($TryList);
            } else {
                $TryListCount = 0;
                if (($EnPos = \strpos($Key, '(')) !== false && \substr($ThisLine, -1, 1) === ')') {
                    $InlineEntity = true;
                    $Key = \substr($Key, 0, $EnPos);
                }
            }
            $KeyLen = \strlen($Key);
            $this->normaliseValue($Key, true);
            if (!$Key) {
                if (\substr($ThisLine, $ThisTab, $DelPos - $ThisTab + 2) !== '0: ') {
                    return false;
                }
                $Key = 0;
            }
            $Value = $InlineEntity ? '{' . \substr($ThisLine, $ThisTab + $KeyLen + 1, -1) . '}' : \substr($ThisLine, $ThisTab + $KeyLen + 2);
            $ValueLen = \strlen($Value);
            $this->normaliseValue($Value);
            if ($ValueLen > 0) {
                if (($this->LastResolvedTag === '!merge' || $Key === '<<') && \is_array($Value) && !$InlineEntity) {
                    $Arr += $this->merge($Value);
                } elseif ($TryListCount !== 0 && (!\is_array($Value) || \count($Value) === $TryListCount)) {
                    if (\is_array($Value)) {
                        $Values = $Value;
                        foreach ($TryList as $Key) {
                            $Arr[$Key] = \array_shift($Values);
                        }
                    } else {
                        foreach ($TryList as $Key) {
                            $Arr[$Key] = $Value;
                        }
                    }
                } elseif ($InlineEntity && \is_array($Value)) {
                    $Arr[$Key] = new \stdClass();
                    foreach ($Value as $EnKey => $EnValue) {
                        $Arr[$Key]->{$EnKey} = $EnValue;
                    }
                } else {
                    $Arr[$Key] = $Value;
                    if ($Value === '[') {
                        $this->FlowSwitchTo = ']';
                    } elseif ($Value === '{') {
                        $this->FlowSwitchTo = '}';
                    }
                }
            }
        } elseif (\strpos($ThisLine, ':') === false && \strlen($ThisLine) > 1) {
            $Value = \substr($ThisLine, $ThisTab);
            $this->normaliseValue($Value);
            $Arr[] = $Value;
            $Key = $this->arrayKeyLast($Arr);
        }

        /**
         * Chomping and indentation indicators.
         * @link https://yaml.org/spec/1.2.2/#8112-block-chomping-indicator
         * @link https://yaml.org/spec/1.2.2/#8111-block-indentation-indicator
         */
        $this->Chomp = '';
        $this->BlockIndent = 0;
        if (\is_string($Value) && \preg_match('~^([|>])(?:([1-9])([+-])?|([+-])([1-9])?)$~', $Value, $Header)) {
            $this->BlockIndent = (int)(($Header[2] ?? '') !== '' ? $Header[2] : ($Header[5] ?? 0));
            $this->Chomp = ($Header[3] ?? '') !== '' ? $Header[3] : ($Header[4] ?? '');
            $Value = $Header[1];
        }

        $this->MultiLine = ($Value === '|');
        $this->MultiLineFolded = ($Value === '>');
        return true;
    }

    /**
     * Reconstruct an inner level of YAML (shouldn't be called directly).
     *
     * @param array $Arr The array to reconstruct from.
     * @param string $Out The reconstructed YAML.
     * @param int $Depth The level depth.
     * @return void
     */
    private function processInner(array $Arr, string &$Out, int $Depth = 0): void
    {
        $Sequential = (\array_keys($Arr) === \range(0, \count($Arr) - 1));
        $NullSet = $this->isNullSet($Arr);
        if ($Depth >= $this->FlowRebuildDepth) {
            $Out .= $Sequential ? '[' : '{';
            $First = true;
            foreach ($Arr as $Key => $Value) {
                if ($First) {
                    $First = false;
                } else {
                    $Out .= ',';
                }
                if ($Value instanceof \stdClass) {
                    $Out .= $this->escapeKey($Key) . '(';
                    $Properties = \get_object_vars($Value);
                    $this->processInner($Properties, $Out, $Depth + 1);
                    $Out .= ')';
                    continue;
                }
                if (!$Sequential) {
                    $Out .= ($this->QuoteKeys ? $this->scalarToString($Key) : $this->escapeKey($Key)) . ':';
                }
                if ($Value instanceof \Maikuolan\Common\LazyArray) {
                    $Out .= ' !lazy';
                    $Value->trigger();
                    $Value = $Value->Data;
                }
                if (\is_array($Value)) {
                    $this->processInner($Value, $Out, $Depth + 1);
                    continue;
                }
                $ToAdd = $this->scalarToString($Value);
                if ($this->DoWithAnchors) {
                    foreach ($this->Anchors as $Name => $Data) {
                        if ($Data === $ToAdd) {
                            if (empty($this->AnchorsDone[$Name])) {
                                $ToAdd = '&' . $Name . ' ' . $ToAdd;
                                $this->AnchorsDone[$Name] = true;
                            } else {
                                $ToAdd = '*' . $Name;
                            }
                            break;
                        }
                    }
                }
                $Out .= $ToAdd;
            }
            $Out .= $Sequential ? ']' : '}';
            if ($Depth === $this->FlowRebuildDepth) {
                $Out .= "\n";
            }
            return;
        }
        foreach ($Arr as $Key => $Value) {
            if ($Key === '---' && $Value === null) {
                $Out .= "---\n";
                continue;
            }
            if ($Key === '...' && $Value === null) {
                $Out .= "...\n";
                continue;
            }
            $ThisDepth = \str_repeat($this->Indent, $Depth);
            if ($NullSet && !$Sequential) {
                $Out .= $ThisDepth . '?';
                $Value = $this->escapeKey($Key);
            } elseif ($Value instanceof \stdClass) {
                $Out .= $ThisDepth . $this->escapeKey($Key) . '(';
                if ($Depth < $this->FlowRebuildDepth - 1) {
                    $Out .= "\n";
                }
                $Properties = \get_object_vars($Value);
                $this->processInner($Properties, $Out, $Depth + 1);
                $Out .= $ThisDepth . ")\n";
                continue;
            } else {
                $Out .= $ThisDepth . ($Sequential ? '-' : ($this->QuoteKeys ? $this->scalarToString($Key) : $this->escapeKey($Key)) . ':');
            }
            if ($Value instanceof \Maikuolan\Common\LazyArray) {
                $Out .= ' !lazy';
                $Value->trigger();
                $Value = $Value->Data;
            }
            if ($Value === []) {
                $Out .= " []\n";
                continue;
            }
            if (\is_array($Value)) {
                if ($Sequential && \key($Value) !== 0 && $Depth < $this->FlowRebuildDepth - 2) {
                    $Append = '';
                    $this->processInner($Value, $Append, $Depth + 2);
                    $Out .= \substr($Append, $Depth + 1);
                    continue;
                } elseif ($Depth < $this->FlowRebuildDepth - 1) {
                    $Out .= "\n";
                }
                $this->processInner($Value, $Out, $Depth + 1);
                continue;
            }
            $Out .= ' ';
            if (\is_string($Value)) {
                if ($this->Demojibakefier !== null && !$this->Demojibakefier->checkConformity($Value, 'UTF-8')) {
                    $ToAdd = '!!binary ' . $this->Quotes . \base64_encode($Value) . $this->Quotes;
                } else {
                    /** Block styles can't preserve leading or trailing blanks. */
                    $HasHash = \strpos($Value, '#') !== false || \preg_match('~^\s|[ \t](?:\n|$)~', $Value);
                    if (!$HasHash && \strpos($Value, "\n") !== false) {
                        if (\preg_match('~\n{2,}$~m', $Value)) {
                            $ToAdd = "|+\n" . $ThisDepth . $this->Indent;
                        } else {
                            $ToAdd = "|\n" . $ThisDepth . $this->Indent;
                        }
                        $ToAdd .= \preg_replace('~\n(?=[^\n])~m', "\n" . $ThisDepth . $this->Indent, $Value);
                    } elseif (!$HasHash && \strpos($Value, '  ') === false && $this->FoldedAt > 0 && \strpos($Value, ' ') !== false && \strlen($Value) >= $this->FoldedAt) {
                        $ToAdd = ">\n" . $ThisDepth . $this->Indent . \wordwrap($Value, $this->FoldedAt, "\n" . $ThisDepth . $this->Indent);
                    } else {
                        $ToAdd = $this->Quotes . $this->escape($Value) . $this->Quotes;
                    }
                }
            } else {
                $ToAdd = $this->scalarToString($Value);
            }
            if ($this->DoWithAnchors) {
                foreach ($this->Anchors as $Name => $Data) {
                    if ($Data === $ToAdd) {
                        if (empty($this->AnchorsDone[$Name])) {
                            $ToAdd = '&' . $Name . ' ' . $ToAdd;
                            $this->AnchorsDone[$Name] = true;
                        } else {
                            $ToAdd = '*' . $Name;
                        }
                        break;
                    }
                }
            }
            $Out .= $ToAdd . "\n";
        }
    }

    /**
     * Escape according to the YAML specification.
     *
     * @param string $Value The string to escape.
     * @param bool $Newlines Whether to escape newlines.
     * @return string The escaped string.
     */
    private function escape(string $Value = '', bool $Newlines = true): string
    {
        if ($this->Quotes === "'") {
            return \str_replace(['\\', '#', "'"], ['\\\\', '\#', "''"], $Value);
        }
        if ($this->Quotes !== '"') {
            return \str_replace(['\\', '#'], ['\\\\', '\#'], $Value);
        }
        $Value = \str_replace('\\', '\\\\', $Value);
        if ($Newlines) {
            $Value = \str_replace("\n", '\n', $Value);
        }
        $Value = \str_replace(
            ['#', "\0", "\7", "\8", "\t", "\x0B", "\x0C", "\x0D", "\x1B", "\xC2\x85", "\xC2\xA0", "\xE2\x80\xA8", "\xE2\x80\xA9"],
            ['\#', '\0', '\a', '\b', '\t', '\v', '\f', '\r', '\e', '\N', '\_', '\L', '\P'],
            $Value
        );
        $Value = \preg_replace_callback([
            '~[\x01-\x06\x0E\x0F\x10-\x1A\x1C-\x1F\x7F\xC0\xC1\xF5-\xFF]~',
            '~[\xC2-\xDF](?![\x80-\xBF])~',
            '~\xE0(?![\xA0-\xBF][\x80-\xBF])~',
            '~[\xE1-\xEC](?![\x80-\xBF]{2})~',
            '~\xED(?![\x80-\x9F][\x80-\xBF])~',
            '~\xF0(?![\x90-\xBF][\x80-\xBF]{2})~',
            '~[\xF1-\xF3](?![\x80-\xBF]{3})~',
            '~\xF4(?![\x80-\x8F][\x80-\xBF]{2})~',
            '~(?<=[\x00-\x7F\xF5-\xFF])[\x80-\xBF]~',
            '~(?<=[\xE0-\xEF])[\x80-\xBF](?![\x80-\xBF])~',
            '~(?<=[\xF0-\xF4])[\x80-\xBF](?![\x80-\xBF]{2})~',
            '~(?<=[\xF0-\xF4][\x80-\xBF])[\x80-\xBF](?![\x80-\xBF])~'
        ], function ($Match) {
            return '\\x' . \bin2hex($Match[0]);
        }, $Value);
        if ($this->EscapeBySpec) {
            $Value = \str_replace(['"', '/'], ['\"', '\/'], $Value);
        }
        return $Value;
    }

    /**
     * Escape keys if necessary (or else there could be problems with hashes).
     *
     * @param string $Key The key to escape.
     * @return string The escaped key.
     */
    private function escapeKey(string $Key = ''): string
    {
        if (\strpos($Key, '#') === false && \strpos($Key, '\\') === false) {
            return $Key;
        }
        return '"' . \str_replace(['\\', '#'], ['\\\\', '\#'], $Key) . '"';
    }

    /**
     * Unescape according to the YAML specification.
     *
     * @param string $Value The string to unescape.
     * @param string $Style The quote style used.
     * @return string The unescaped string.
     */
    private function unescape(string $Value = '', string $Style = '"'): string
    {
        if ($Style === '"' || $Style === "\xE2\x80\x9C" || $Style === "\x91") {
            \set_error_handler(function ($errno) {
                return;
            });
            $Value = \preg_replace([
                '~(?<!\\\\)\\\\((?:\\\\{2})*)#~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)0~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)a~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)b~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)t~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)n~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)v~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)f~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)r~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)e~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)"~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)/~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)N~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)_~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)L~',
                '~(?<!\\\\)\\\\((?:\\\\{2})*)P~'
            ], ['\1#', "\\1\0", "\\1\7", "\\1\x08", "\\1\t", "\\1\n", "\\1\x0B", "\\1\x0C", "\\1\x0D", "\\1\x1B", '\1"', '\1/', "\\1\xC2\x85", "\\1\xC2\xA0", "\\1\xE2\x80\xA8", "\\1\xE2\x80\xA9"], $Value);
            $Value = \preg_replace_callback('~(?<!\\\\)\\\\((?:\\\\{2})*)x([\dA-Fa-f]{2})~', function ($Captured) {
                return ($Decoded = \hex2bin($Captured[2])) === false ? $Captured[0] : $Captured[1] . $Decoded;
            }, $Value);
            $Value = \preg_replace_callback('~(?<!\\\\)\\\\((?:\\\\{2})*)u([\dA-Fa-f]{4})~', function ($Captured) {
                if (($Decoded = \hex2bin($Captured[2])) === false) {
                    return $Captured[0];
                }
                $Reversed = ($Attempt = \iconv('UTF-16BE', 'UTF-8', $Decoded)) === false ? '' : \iconv('UTF-8', 'UTF-16BE', $Attempt);
                return $Captured[1] . (($Attempt !== false && \strcmp($Reversed, $Decoded) === 0) ? $Attempt : $Decoded);
            }, $Value);
            $Value = \preg_replace_callback('~(?<!\\\\)\\\\((?:\\\\{2})*)U([\dA-Fa-f]{8})~', function ($Captured) {
                if (($Decoded = \hex2bin($Captured[2])) === false) {
                    return $Captured[0];
                }
                $Reversed = ($Attempt = \iconv('UTF-32BE', 'UTF-8', $Decoded)) === false ? '' : \iconv('UTF-8', 'UTF-32BE', $Attempt);
                return $Captured[1] . (($Attempt !== false && \strcmp($Reversed, $Decoded) === 0) ? $Attempt : $Decoded);
            }, $Value);
            $Value = \str_replace('\\\\', '\\', $Value);
            \restore_error_handler();
            return $Value;
        }
        if ($Style === "'" || $Style === "\xE2\x80\x98" || $Style === "\x93") {
            return \str_replace(["''", '\#', '\\\\'], ["'", '#', '\\'], $Value);
        }
        return \str_replace(['\#', '\\\\'], ['#', '\\'], $Value);
    }

    /**
     * Check whether an array is a null set.
     *
     * @param array $Arr The array.
     * @return bool True for null set; False otherwise.
     */
    private function isNullSet(array $Arr): bool
    {
        foreach ($Arr as $Value) {
            if ($Value !== null) {
                return false;
            }
        }
        return true;
    }

    /**
     * Coerces a value according to the specified tag.
     *
     * @param mixed $Value The value to be coerced.
     * @param bool $EnforceScalar Whether to enforce using scalar data.
     * @param string $Tag The resolved tag.
     * @throws If unserialisation is allowed and malformed data is encountered.
     * @return mixed The coerced value.
     */
    private function coerce($Value, bool $EnforceScalar, string $Tag)
    {
        /**
         * @link https://yaml.org/type/null.html
         */
        if ($Tag === '!null') {
            return null;
        }

        /**
         * A mapping used where a scalar is expected provides its "=" value.
         * @link https://yaml.org/type/value.html
         */
        if (\in_array($Tag, ['!bool', '!float', '!int', '!str', '!timestamp'], true)) {
            $Value = $this->defaultValue($Value);
        }

        /**
         * @link https://yaml.org/type/timestamp.html
         */
        if ($Tag === '!timestamp') {
            if (!$this->ResolveTimestamps || !\is_string($Value)) {
                return $Value;
            }
            return $this->toTimestamp($Value) ?? $Value;
        }

        /** Not executed for keys. */
        if (!$EnforceScalar) {
            /**
             * Pairs are a sequence of single-key mappings, so duplicate keys are preserved.
             * @link https://yaml.org/type/pairs.html
             */
            if ($Tag === '!pairs') {
                if (!\is_array($Value)) {
                    return $Value;
                }
                $Arr = [];
                $Sequential = \array_keys($Value) === \range(0, \count($Value) - 1);
                foreach ($Value as $ThisKey => $ThisValue) {
                    if (!$Sequential) {
                        $Arr[] = [$ThisKey => $ThisValue];
                        continue;
                    }
                    if (\is_string($ThisValue) && \strpos($ThisValue, ': ') !== false) {
                        $this->normaliseValue($ThisValue);
                        if (\is_string($ThisValue)) {
                            $ThisValue = '{' . \trim($ThisValue) . '}';
                            $this->normaliseValue($ThisValue);
                        }
                    }
                    $Arr[] = $ThisValue;
                }
                return $Arr;
            }

            /**
             * A "map" in YAML <-> An "associative array" in PHP.
             * Because PHP arrays always have an "order" (i.e., a key index), I
             * see no effective difference between !!map and !!omap in the
             * context of a YAML handler written for PHP.
             * @link https://yaml.org/type/map.html
             * @link https://yaml.org/type/omap.html
             */
            if ($Tag === '!map' || $Tag === '!omap') {
                if (!\is_array($Value)) {
                    if (\is_string($Value)) {
                        $this->normaliseValue($Value);
                    }
                    return [$Value];
                }
                $Arr = [];
                foreach ($Value as $ThisKey => $ThisValue) {
                    if (\is_string($ThisKey)) {
                        $this->normaliseValue($ThisKey, true);
                    }
                    if (\is_string($ThisValue)) {
                        $this->normaliseValue($ThisValue);
                    }
                    $Arr[$ThisKey] = $ThisValue;
                }
                return $Arr;
            }

            /**
             * A "sequence" in YAML <-> A "numeric array" in PHP.
             * @link https://yaml.org/type/seq.html
             */
            if ($Tag === '!seq') {
                if (!\is_array($Value)) {
                    if (\is_string($Value)) {
                        $this->normaliseValue($Value);
                    }
                    return [$Value];
                }
                $Arr = [];
                foreach ($Value as $ThisValue) {
                    if (\is_string($ThisValue)) {
                        $this->normaliseValue($ThisValue);
                    }
                    $Arr[] = $ThisValue;
                }
                return $Arr;
            }

            /**
             * A "set" in YAML <-> Equivalent to an array with all null values.
             * @link https://yaml.org/type/set.html
             */
            if ($Tag === '!set') {
                if (!\is_array($Value)) {
                    return [$Value => null];
                }
                $Arr = [];
                $IsList = \array_keys($Value) === \range(0, \count($Value) - 1);
                foreach ($Value as $ThisKey => $ThisValue) {
                    if ($ThisValue === null && !$IsList) {
                        /** The members of a mapping with null values (e.g., "? a", "a:", or "{a, b}") are its keys. */
                        $Arr[$ThisKey] = null;
                        continue;
                    }
                    if (!\is_scalar($ThisValue)) {
                        continue;
                    }
                    $Arr[$ThisValue] = null;
                }
                return $Arr;
            }

            /** Unserialising a PHP object. */
            if ($Tag === 'php/object') {
                return $this->AllowObjectUnserialize && \is_string($Value) && $Value !== '' ? \unserialize($Value) : $Value;
            }

            /** For extending with other non-scalar coercion. */
            if (\method_exists($this, $Tag . 'TagNonScalar')) {
                return $this->{$Tag . 'TagNonScalar'}($Value);
            }
        }

        if (\is_string($Value)) {
            $ValueLen = \strlen($Value);
            $ValueLow = \strtolower($Value);
        } else {
            if (\is_array($Value)) {
                $ValueLen = \count($Value);
            } else {
                $ValueLen = empty($Value) ? 0 : 1;
            }
            $ValueLow = '';
        }

        /**
         * @link https://yaml.org/type/bool.html
         */
        if ($Tag === '!bool') {
            if (\is_bool($Value)) {
                return $Value;
            }
            if (!\is_scalar($Value)) {
                return $ValueLen > 0;
            }
            if ($ValueLow === 'false' || $ValueLow === 'n' || $ValueLow === 'no' || $ValueLow === 'off' || $Value === '-' || $ValueLen === 0 || $ValueLow === 'null' || $Value === '~') {
                return false;
            }
            return (bool)$Value;
        }

        /**
         * @link https://yaml.org/type/float.html
         */
        if ($Tag === '!float') {
            if (\is_float($Value)) {
                return $Value;
            }
            if (!\is_scalar($Value)) {
                return (float)$ValueLen;
            }
            if ($ValueLow === 'true' || $ValueLow === 'on' || $ValueLow === 'y' || $ValueLow === 'yes' || $Value === '+') {
                return 1.0;
            }
            return (float)\str_replace('_', '', $Value);
        }

        /**
         * @link https://yaml.org/type/int.html
         */
        if ($Tag === '!int') {
            if (\is_int($Value)) {
                return $Value;
            }
            if (!\is_scalar($Value)) {
                return $ValueLen;
            }
            if ($ValueLow === 'true' || $ValueLow === 'on' || $ValueLow === 'y' || $ValueLow === 'yes' || $Value === '+') {
                return 1;
            }
            return (int)\str_replace('_', '', $Value);
        }

        /**
         * @link https://yaml.org/type/str.html
         */
        if ($Tag === '!str') {
            if ($Value === null) {
                return 'null';
            }
            if ($Value === true) {
                return 'true';
            }
            if ($Value === false) {
                return 'false';
            }
            if (\is_string($Value)) {
                return $Value;
            }
            return \is_scalar($Value) ? (string)$Value : '';
        }

        /**
         * @link https://yaml.org/type/binary.html
         */
        if ($Tag === '!binary') {
            return \is_string($Value) && $Value !== '' ? \base64_decode(\preg_replace('~\s~', '', $Value)) : '';
        }

        /** PHP constants. */
        if ($Tag === 'php/const') {
            return \is_string($Value) && $Value !== '' && \defined($Value) ? \constant($Value) : $Value;
        }

        /** For extending with other scalar coercion. */
        if (\method_exists($this, $Tag . 'Tag')) {
            return $this->{$Tag . 'Tag'}($Value);
        }

        /** Tags intended for working with strings only. */
        if (\is_string($Value)) {
            /** Hash functions. */
            if (\substr($Tag, 0, 5) === 'hash:') {
                $Algo = \substr($Tag, 5);
                if (\in_array($Algo, \hash_algos(), true)) {
                    return \hash($Algo, $Value);
                }
            }

            /** Permitted PHP string functions. */
            if (\preg_match($this->AllowedStringTagsPattern, $Tag) && \function_exists($Tag)) {
                /** Needed to ensure that older PHP versions are consistent with PHP 8.1's behaviour. */
                if (\preg_match('~^(?:html(?:_entity_decode|entities|specialchars(?:_decode)?))$~', $Tag)) {
                    return $Tag($Value, \ENT_QUOTES | \ENT_SUBSTITUTE | \ENT_HTML401);
                }

                /** Default function invocation. */
                return $Tag($Value);
            }
        }

        /** Permitted numeric PHP functions. */
        if (\is_numeric($Value) && \function_exists($Tag)) {
            if (\preg_match($this->AllowedNumericTagsPattern, $Tag)) {
                $Value = \strpos($Value, '.') === false ? (int)$Value : (float)$Value;
                return $Tag($Value);
            } elseif (\preg_match($this->AllowedIntegerTagsPattern, $Tag)) {
                return $Tag((int)$Value);
            } elseif (\preg_match($this->AllowedFloatTagsPattern, $Tag)) {
                return $Tag((float)$Value);
            }
        }

        /** The specified tag isn't supported. Return the value verbatim. */
        return $Value;
    }

    /**
     * Prepares an array to be merged according to spec.
     * @link https://yaml.org/type/merge.html
     *
     * @param array $Arr The array to be merged.
     * @return array The prepared array.
     */
    private function merge(array $Arr): array
    {
        /** Reset last resolved tag. */
        $this->LastResolvedTag = '';

        $NewArr = [];
        foreach ($Arr as $Key => $Value) {
            if (\is_int($Key)) {
                if (\is_array($Value)) {
                    $NewArr += $this->merge($Value);
                }
                continue;
            }
            $NewArr[$Key] = $Value;
        }
        return $NewArr;
    }

    /**
     * Attempts to process flow collections and JSON data.
     * @link https://yaml.org/spec/1.2.2/#74-flow-collection-styles
     *
     * @param string $In The raw data to be processed.
     * @param array $Arr Where to process that data.
     * @param string $Brace The type of bracing used (determines whether the
     *      data should be processed as a flow sequence or as flow mappings).
     * @param bool $SequencesOnly Whether to restrict operation to sequences only.
     * @return bool True for process success. False for process failure.
     */
    private function flowControl(string $In, array &$Arr, string $Brace, bool $SequencesOnly = false): bool
    {
        /** Reset the array where we're processing the data. */
        $Arr = [];

        /** Empty flow sequence. */
        if ($Brace === '[' && \trim(\substr($In, 1, -1)) === '') {
            return true;
        }

        /** Flow sequence. */
        if ($Brace === '[') {
            $Split = $this->splitFlow(\substr($In, 1, -1));
            $Segment = '';
            $SequenceDepth = 0;
            $MappingDepth = 0;

            /**
             * Iterate through each split. Merge segments together if recursive
             * sequences or mappings are detected.
             */
            foreach ($Split as $Try) {
                $Trimmed = \trim($Try);
                $Start = \substr($Trimmed, 0, 1);
                $End = \substr($Trimmed, -1);
                $Segment = ($SequenceDepth < 1 && $MappingDepth < 1) ? $Try : $Segment . ',' . $Try;
                $this->flowControlDepth($Start, $End, $SequenceDepth, $MappingDepth);
                if ($SequenceDepth < 1 && $MappingDepth < 1) {
                    $Arr[] = $Segment;
                }
            }

            /** Fail if braces aren't balanced. */
            if ($SequenceDepth > 0 || $MappingDepth > 0) {
                return false;
            }

            foreach ($Arr as &$Working) {
                $this->normaliseValue($Working, $SequencesOnly);
            }
            return true;
        }

        /** Guard. */
        if ($SequencesOnly) {
            return false;
        }

        /** Flow mappings. */
        if ($Brace === '{') {
            $Key = '';
            $Split = $this->splitFlow(\substr($In, 1, -1));
            $Segment = '';
            $SequenceDepth = 0;
            $MappingDepth = 0;

            /**
             * Iterate through each split. Merge segments together if recursive
             * sequences or mappings are detected.
             */
            foreach ($Split as $Try) {
                /** Guard for trailing commas. */
                if (\trim($Try) === '') {
                    continue;
                }

                if ($SequenceDepth < 1 && $MappingDepth < 1) {
                    if (($CPos = \strpos($Try, ':')) === false) {
                        if (\strlen($Key) && isset($Arr[$Key])) {
                            $Trimmed = \trim($Arr[$Key]);
                            $First = \substr($Trimmed, 0, 1);
                            $Last = \substr($Trimmed, -1);

                            /** Might belong to the previous entry, in case the value contains commas. */
                            if (($First === '"' && $Last !== '"') || ($First === "'" && $Last !== "'")) {
                                $Arr[$Key] .= ',' . $Try;
                                continue;
                            }
                        }

                        /** An entry without a value (e.g., in "{a, b}") has a null value. */
                        $Key = \trim($Try);
                        $Arr[$Key] = null;
                        continue;
                    }
                    $Key = \trim(\substr($Try, 0, $CPos));

                    /** Fail immediately if the key is empty. */
                    if (\strlen($Key) < 1) {
                        return false;
                    }

                    $Value = \substr($Try, $CPos + 1);
                } else {
                    $Value = $Try;
                }
                $Trimmed = \trim($Value);
                $Start = \substr($Trimmed, 0, 1);
                $End = \substr($Trimmed, -1);
                $Segment = ($SequenceDepth < 1 && $MappingDepth < 1) ? $Value : $Segment . ',' . $Try;
                $this->flowControlDepth($Start, $End, $SequenceDepth, $MappingDepth);
                if ($SequenceDepth < 1 && $MappingDepth < 1) {
                    $Arr[$Key] = $Segment;
                }
            }

            /** Fail if braces aren't balanced. */
            if ($SequenceDepth > 0 || $MappingDepth > 0) {
                return false;
            }

            $NewArr = [];
            foreach ($Arr as $Key => $Value) {
                $this->normaliseValue($Key, true);
                if ($Value !== null) {
                    $this->normaliseValue($Value);
                }
                $NewArr[$Key] = $Value;
            }
            if (isset($NewArr['<<']) && \is_array($NewArr['<<'])) {
                $MergeData = $NewArr['<<'];
                unset($NewArr['<<']);
                $NewArr += $this->merge($MergeData);
            }
            $Arr = $NewArr;
            return true;
        }

        /** Unknown brace type used. Report failure. */
        return false;
    }

    /**
     * Split a flow collection at its commas, ignoring commas within quotes.
     *
     * @param string $In The content of the flow collection.
     * @return array The segments.
     */
    private function splitFlow(string $In): array
    {
        \preg_match_all('~(?:(?<=^|[\[{,:])\s*(?:"(?:[^"\\\\]|\\\\.)*"|\'(?:[^\']|\'\')*\')|[^,])*+(?=,|$)~sD', $In, $Matches, \PREG_OFFSET_CAPTURE);
        $Out = [];
        $Next = 0;
        foreach ($Matches[0] as $Match) {
            if ($Match[1] >= $Next) {
                $Out[] = $Match[0];
                $Next = $Match[1] + \strlen($Match[0]) + 1;
            }
        }
        return $Out;
    }

    /**
     * Determine recursion depth within flow control operation.
     *
     * @param string $Start The start character.
     * @param string $End The end character.
     * @param int $SequenceDepth Current depth for flow sequences.
     * @param int $MappingDepth Current depth for flow mappings.
     * @return void
     */
    private function flowControlDepth(string $Start, string $End, int &$SequenceDepth, int &$MappingDepth): void
    {
        if ($SequenceDepth > 0) {
            if ($Start === '[') {
                $SequenceDepth++;
            }
            if ($End === ']') {
                $SequenceDepth--;
            }
        } elseif ($MappingDepth > 0) {
            if ($Start === '{') {
                $MappingDepth++;
            }
            if ($End === '}') {
                $MappingDepth--;
            }
        } elseif ($SequenceDepth < 1 && $MappingDepth < 1) {
            if ($Start === '[') {
                $SequenceDepth++;
                if ($End === ']') {
                    $SequenceDepth--;
                }
            } elseif ($Start === '{') {
                $MappingDepth++;
                if ($End === '}') {
                    $MappingDepth--;
                }
            }
        }
    }

    /**
     * Polyfill for array_key_last (we can ditch this at the next major
     * version, when/if we increase the minimum required PHP version).
     *
     * @param array $Arr The array.
     * @return mixed The last key of the array.
     */
    private function arrayKeyLast(array &$Arr)
    {
        if (\function_exists('array_key_last')) {
            return \array_key_last($Arr);
        }
        \end($Arr);
        $Key = \key($Arr);
        \reset($Arr);
        return $Key;
    }

    /**
     * Flattens an array.
     *
     * @param mixed $In The array.
     * @return mixed The flatten array (if it's an array).
     */
    private function flattenTagNonScalar($In)
    {
        /** Return the input verbatim if it isn't an array. */
        if (!\is_array($In)) {
            return $In;
        }

        $NewArr = [];
        foreach ($In as $Key => $Value) {
            if (\is_array($Value)) {
                $NewArr = \array_merge($NewArr, $this->flattenTagNonScalar($Value));
                continue;
            }
            $NewArr[$Key] = $Value;
        }
        return $NewArr;
    }

    /**
     * Wrapper for ord.
     *
     * @param string $In Input.
     * @return int Output.
     */
    private function ordTag($In)
    {
        if (\strlen($In) > 0) {
            $In = \substr($In, 0, 1);
        } else {
            return 0;
        }
        return \ord($In);
    }

    /**
     * Wrapper for chr.
     *
     * @param string $In Input.
     * @return string Output.
     */
    private function chrTag($In)
    {
        $In = (int)$In;
        if ($In < 0 || $In > 255) {
            return '';
        }
        return \chr($In);
    }

    /**
     * Convert various scalars to strings.
     *
     * @param mixed $In The scalar.
     * @throws Error if provided an unsupported data type.
     * @link https://github.com/Maikuolan/Common/blob/v2/docs/YAML.md#supported-data-types
     * @return string The string.
     */
    private function scalarToString($In): string
    {
        if ($In === true) {
            return 'true';
        }
        if ($In === false) {
            return 'false';
        }
        if ($In === null) {
            return 'null';
        }
        if ($In === INF) {
            return '.inf';
        }
        if ($In === -INF) {
            return '-.inf';
        }
        if (\is_float($In)) {
            if (is_nan($In)) {
                return '.nan';
            }
            return \var_export($In, true);
        }
        if (\is_int($In)) {
            return $In;
        }
        if (\is_string($In)) {
            if ($this->Demojibakefier !== null && !$this->Demojibakefier->checkConformity($In, 'UTF-8')) {
                return '!!binary ' . $this->Quotes . \base64_encode($In) . $this->Quotes;
            }
            return $this->Quotes . $this->escape($In) . $this->Quotes;
        }
        if ($In instanceof \DateTimeInterface) {
            $Time = \DateTimeImmutable::createFromFormat('U.u', $In->format('U.u'))->setTimezone(new \DateTimeZone('UTC'));
            $Fraction = \rtrim($Time->format('u'), '0');
            return '!!timestamp ' . $Time->format('Y-m-d\TH:i:s') . ($Fraction === '' ? '' : '.' . $Fraction) . 'Z';
        }
        if (\is_object($In)) {
            if ($this->AllowObjectSerialize) {
                return '!php/object ' . $this->Quotes . $this->escape(\serialize($In)) . $this->Quotes;
            } elseif (\method_exists($In, '__toString')) {
                return $this->Quotes . $this->escape((string)$In) . $this->Quotes;
            }
            throw new \Error('Non-stringable object detected while attempting to reconstruct YAML data');
        }
        throw new \Error('Unsupported data type provided to scalarToString while attempting to reconstruct YAML data');
    }
}
