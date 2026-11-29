<?php

declare(strict_types=1);

namespace Keel\Console\Install;

/**
 * Adds a class to the list a config file passes to its config object: a provider to
 * `new ServicesConfig([...])`, a middleware to `new HttpConfig(middleware: [...])`. Works on the
 * tokens of the file, so formatting and comments survive; imports the class with a `use` line
 * unless its short name is taken. A file that does not exist is created.
 *
 * @internal used by keel:install
 */
final class ConfigEditor
{
    public const string CREATED = 'created';

    public const string ADDED = 'added';

    public const string PRESENT = 'present';

    /** The list was not found: the file is left alone and the entry must be added by hand. */
    public const string MANUAL = 'manual';

    /**
     * @param class-string $configClass e.g. ServicesConfig::class
     * @param class-string $entry       the class to add
     * @param string       $argument    named argument used when the file is created ("providers", "middleware")
     *
     * @return self::CREATED|self::ADDED|self::PRESENT|self::MANUAL
     */
    public static function addToFile(string $path, string $configClass, string $entry, string $argument, bool $dryRun = false): string
    {
        if (!is_file($path)) {
            if (!$dryRun) {
                self::write($path, self::create($configClass, $entry, $argument));
            }

            return self::CREATED;
        }

        $source = (string) file_get_contents($path);
        $edited = self::add($source, $configClass, $entry, $argument);
        if ($edited === null) {
            return self::MANUAL;
        }
        if ($edited === $source) {
            return self::PRESENT;
        }
        if (!$dryRun) {
            self::write($path, $edited);
        }

        return self::ADDED;
    }

    /**
     * @param class-string $configClass
     * @param class-string $entry
     */
    public static function create(string $configClass, string $entry, string $argument): string
    {
        $imports = [$configClass, $entry];
        sort($imports);

        return "<?php\n\ndeclare(strict_types=1);\n\n"
            . implode('', array_map(static fn(string $class): string => 'use ' . $class . ";\n", $imports))
            . "\nreturn new " . self::short($configClass) . '(' . $argument . ": [\n    " . self::short($entry) . "::class,\n]);\n";
    }

    /**
     * The source with $entry added to the list of the first `new <ConfigClass>(` call; the source
     * unchanged when the entry is there already; null when no such list is found.
     *
     * @param class-string $configClass
     * @param class-string $entry
     */
    public static function add(string $source, string $configClass, string $entry, ?string $argument = null): ?string
    {
        try {
            $tokens = \PhpToken::tokenize($source, \TOKEN_PARSE);
        } catch (\ParseError) {
            return null;
        }
        $opening = $tokens[0] ?? null;
        if ($opening === null || !$opening->is(\T_OPEN_TAG)) {
            return null;
        }
        $tokens = array_values(array_filter($tokens, static fn(\PhpToken $t): bool => !$t->isIgnorable()));
        $imports = [];
        $short = self::short($entry);
        $entryAlias = null;
        $namespace = '';
        $anchor = strlen($opening->text);
        $shortInUse = false;
        $list = null;
        foreach ($tokens as $i => $token) {
            if ($token->is([\T_STRING, \T_NAME_QUALIFIED]) && strcasecmp(explode('\\', $token->text, 2)[0], $short) === 0) {
                $shortInUse = true;
            }
            if ($token->is(\T_NAMESPACE)) {
                if ($namespace !== '' || ($tokens[$i + 2]->text ?? null) !== ';') {
                    return null;
                }
                $namespace = $tokens[$i + 1]->text;
            } elseif ($token->is(\T_USE)) {
                $name = $tokens[$i + 1] ?? null;
                if ($name?->text === '(') {
                    continue; // Variables captured by a closure.
                }
                if ($name === null || !$name->is([\T_STRING, \T_NAME_QUALIFIED, \T_NAME_FULLY_QUALIFIED])) {
                    return null;
                }
                $aliased = ($tokens[$i + 2] ?? null)?->is(\T_AS) === true;
                $semicolon = $tokens[$i + ($aliased ? 4 : 2)] ?? null;
                if ($semicolon === null || $semicolon->text !== ';') {
                    return null;
                }
                $class = ltrim($name->text, '\\');
                $alias = $aliased ? $tokens[$i + 3]->text : self::short($class);
                $imports[strtolower($alias)] = $class;
                if ($list !== null) {
                    return null;
                }
                if (strcasecmp($class, $entry) === 0) {
                    $entryAlias = $alias;
                }
                $anchor = $semicolon->pos + 1;
            } elseif ($token->is(\T_DECLARE)) {
                $semicolon = $tokens[$i + 6] ?? null;
                if ($semicolon === null || $semicolon->text !== ';') {
                    return null;
                }
                $anchor = $semicolon->pos + 1;
            } elseif ($token->is([\T_CLASS, \T_INTERFACE, \T_TRAIT, \T_ENUM, \T_INLINE_HTML])) {
                return null;
            } elseif ($token->is(\T_NEW)) {
                $name = $tokens[$i + 1]->text ?? '';
                if (strcasecmp(self::resolve($name, $namespace, $imports), $configClass) !== 0) {
                    continue;
                }
                if ($list !== null || !in_array($tokens[$i - 1]->id ?? null, [\T_RETURN, \T_DOUBLE_ARROW], true)
                    || ($tokens[$i + 2]->text ?? null) !== '(') {
                    return null;
                }
                $first = $i + 3;
                if (($tokens[$first + 1]->text ?? null) === ':') {
                    if ($argument !== null && $tokens[$first]->text !== $argument) {
                        return null;
                    }
                    $first += 2;
                }
                $list = self::findList($tokens, $first, $entry, $namespace, $imports);
                if ($list === null) {
                    return null;
                }
            }
        }
        if ($list === null || $list['present']) {
            return $list === null ? null : $source;
        }

        if ($entryAlias !== null) {
            return self::insert($source, $list, $entryAlias . '::class');
        }
        // Importing a name already used elsewhere in the file could change its meaning there.
        if ($namespace !== '' || $shortInUse || isset($imports[strtolower($short)])) {
            return self::insert($source, $list, '\\' . $entry . '::class');
        }
        $line = 'use ' . $entry . ";\n";
        $edited = self::insert($source, $list, $short . '::class');
        if ($anchor === strlen($opening->text)) {
            return substr($edited, 0, $anchor) . "\n" . $line . "\n" . ltrim(substr($edited, $anchor));
        }
        // On compact lines a fully qualified entry avoids moving code or comments.
        if ($anchor >= $list['open'] || preg_match('/\G[ \t]*\r?\n/', $source, $match, 0, $anchor) !== 1) {
            return self::insert($source, $list, '\\' . $entry . '::class');
        }
        $end = $anchor + strlen($match[0]);

        return substr($edited, 0, $end) . ($imports === [] ? "\n" : '') . $line . substr($edited, $end);
    }

    /** @param array<string, string> $imports */
    private static function resolve(string $name, string $namespace, array $imports): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }
        $parts = explode('\\', $name, 2);
        $prefix = $imports[strtolower($parts[0])] ?? null;

        return $prefix === null ? ltrim($namespace . '\\' . $name, '\\') : $prefix . (isset($parts[1]) ? '\\' . $parts[1] : '');
    }

    /**
     * @param list<\PhpToken>       $tokens
     * @param array<string, string> $imports
     *
     * @return array{open: int, close: int, last: int, comma: bool, present: bool}|null
     */
    private static function findList(array $tokens, int $start, string $entry, string $namespace, array $imports): ?array
    {
        if (($tokens[$start]->text ?? null) !== '[') {
            return null;
        }
        $present = false;
        $depth = 1;
        $item = $start + 1;
        $pairEnd = null;
        for ($i = $item, $count = count($tokens); $i < $count; $i++) {
            $text = $tokens[$i]->text;
            if ($depth === 1 && ($text === ',' || $text === ']')) {
                if ($i > $item) {
                    // A class constant or [class constant, constructor arguments].
                    $pair = $tokens[$item]->text === '[';
                    $name = $item + (int) $pair;
                    if (!($tokens[$name] ?? null)?->is([\T_STRING, \T_NAME_FULLY_QUALIFIED, \T_NAME_QUALIFIED])
                        || ($tokens[$name + 1]->text ?? null) !== '::' || strcasecmp($tokens[$name + 2]->text ?? '', 'class') !== 0
                        || ($pair ? ($tokens[$name + 3]->text ?? null) !== ',' || $pairEnd !== $i - 1 : $name + 3 !== $i)) {
                        return null;
                    }
                    $present = $present || strcasecmp(self::resolve($tokens[$name]->text, $namespace, $imports), $entry) === 0;
                }
                if ($text === ']') {
                    $next = $i + (($tokens[$i + 1]->text ?? null) === ',' ? 2 : 1);
                    if (($tokens[$next]->text ?? null) !== ')') {
                        return null;
                    }
                    $last = $tokens[$i - 1];

                    return ['open' => $tokens[$start]->pos, 'close' => $tokens[$i]->pos, 'last' => $last->pos + strlen($last->text), 'comma' => $last->text === ',', 'present' => $present];
                }
                $item = $i + 1;
                $pairEnd = null;
            } elseif (in_array($text, ['[', '(', '{'], true)) {
                $depth++;
            } elseif (in_array($text, [']', ')', '}'], true)) {
                $depth--;
                if ($depth === 1 && $text === ']') {
                    $pairEnd ??= $i;
                }
            }
        }

        return null;
    }

    /**
     * The source with $reference appended to the list, following its layout: on a line of its
     * own in a multi-line list (after any comment that ends the last line), inline otherwise.
     *
     * @param array{open: int, close: int, last: int, comma: bool} $list
     */
    private static function insert(string $source, array $list, string $reference): string
    {
        ['open' => $open, 'close' => $close, 'last' => $last, 'comma' => $comma] = $list;
        $inner = substr($source, $open + 1, $close - $open - 1);
        $lineIndent = self::lineIndent($source, $open);
        $empty = $last === $open + 1;

        if ($empty && trim($inner) === '') {
            return substr($source, 0, $open + 1) . "\n" . $lineIndent . '    ' . $reference . ",\n" . $lineIndent . substr($source, $close);
        }
        if (!str_contains($inner, "\n")) {
            return substr($source, 0, $last) . ($empty || $comma ? ($empty ? '' : ' ') : ', ') . $reference . substr($source, $last, $close - $last) . substr($source, $close);
        }

        $indent = preg_match('/\n([ \t]*)\S/', $inner, $parts) === 1 ? $parts[1] : $lineIndent . '    ';
        if (!$empty && !$comma) {
            $source = substr($source, 0, $last) . ',' . substr($source, $last);
            $last++;
            $close++;
        }
        $beforeClose = substr($source, 0, $close);
        if (preg_match('/\n[ \t]*$/D', $beforeClose, $match) === 1) {
            $lineStart = $close - strlen($match[0]) + 1;

            return substr($source, 0, $lineStart) . $indent . $reference . ",\n" . substr($source, $lineStart);
        }

        return $beforeClose . "\n" . $indent . $reference . ",\n" . $lineIndent . substr($source, $close);
    }

    private static function lineIndent(string $source, int $offset): string
    {
        $start = strrpos(substr($source, 0, $offset), "\n");
        $line = substr($source, $start === false ? 0 : $start + 1, $offset);

        return preg_match('/^[ \t]*/', $line, $parts) === 1 ? $parts[0] : '';
    }

    private static function short(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? $class : substr($class, $position + 1);
    }

    private static function write(string $path, string $source): void
    {
        $directory = dirname($path);
        if (!is_dir($directory) && !mkdir($directory, 0o775, true) && !is_dir($directory)) {
            throw new \RuntimeException(sprintf('Cannot create directory "%s"', $directory));
        }
        if (file_put_contents($path, $source) === false) {
            throw new \RuntimeException(sprintf('Cannot write "%s"', $path));
        }
    }
}
