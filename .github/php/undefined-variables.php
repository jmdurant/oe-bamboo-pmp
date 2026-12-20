<?php
/**
 * A variable a function reads but never assigns is null at run time, and PHP only warns: pnotes-fhir b9d8c3c returned
 * 'chain_hash'=>$hash after the refactor removed $hash, and every approved assessment receipt read as never run (run
 * 20261219-210917). This gate fails on such a read.
 *
 * Per function, method or closure scope: a variable read there and never assigned, received (parameter, use, foreach,
 * catch, global, static, destructuring) or passed to a call (which may fill it by reference) anywhere in that scope.
 * Order is ignored, so a reported read is undefined on every path. File-level code is not checked (templates read
 * what their includer defined); a scope that uses $$name, extract, compact, get_defined_vars, parse_str, eval or a plain include/require
 * (a config file such as sqlconf.php defines the includer's variables; *_once loads classes) is skipped. A class declared inside a function (new class { ... }) is checked like a file: only its methods. Arrow functions share the enclosing scope.
 *
 * Canonical copy: practice-stack cli/data/php/undefined-variables.php; each PHP repository carries it byte-identical
 * as .github/php/undefined-variables.php with "gate: php .github/php/undefined-variables.php" (php-gate-presence.py).
 *
 *   php .github/php/undefined-variables.php [file.php ...]   (default: every tracked *.php outside vendor/)
 */
if (PHP_SAPI !== 'cli') { exit(2); }

const UV_SKIP_SCOPE = ['extract', 'compact', 'get_defined_vars', 'eval', 'parse_str'];
const UV_ALWAYS = ['$this', '$GLOBALS', '$_GET', '$_POST', '$_REQUEST', '$_SERVER', '$_COOKIE', '$_FILES', '$_ENV',
    '$_SESSION', '$http_response_header', '$argv', '$argc'];
const UV_ASSIGN = ['=', T_PLUS_EQUAL, T_MINUS_EQUAL, T_MUL_EQUAL, T_DIV_EQUAL, T_CONCAT_EQUAL, T_MOD_EQUAL,
    T_AND_EQUAL, T_OR_EQUAL, T_XOR_EQUAL, T_SL_EQUAL, T_SR_EQUAL, T_POW_EQUAL, T_COALESCE_EQUAL];

function uv_tokens(string $code): array
{
    $out = [];
    foreach (token_get_all($code) as $t) {
        if (is_array($t) && in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) continue;
        $out[] = is_array($t) ? $t : [$t, $t, 0];
    }
    return $out;
}

function uv_is(array $t, $kind): bool { return $t[0] === $kind; }

/** & before a variable: PHP 8.1+ tokenizes it as T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG. */
function uv_amp(array $t): bool
{
    return $t[0] === '&' || (defined('T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG') && $t[0] === T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG);
}

/** Index of the token closing the bracket opened at $i. */
function uv_close(array $tk, int $i): int
{
    $pairs = ['(' => ')', '[' => ']', '{' => '}'];
    $depth = 0;
    for ($n = count($tk); $i < $n; $i++) {
        $v = $tk[$i][0];
        if ($v === '(' || $v === '[' || $v === '{' || $v === T_CURLY_OPEN || $v === T_DOLLAR_OPEN_CURLY_BRACES || $v === T_ATTRIBUTE) $depth++;
        elseif ($v === ')' || $v === ']' || $v === '}') { if (--$depth === 0) return $i; }
    }
    return $n - 1;
}

/**
 * Analyse tokens [$from, $to) as one scope with $defined already received. Nested function and closure bodies are
 * analysed as their own scopes; arrow functions stay in this one.
 */
function uv_scope(array $tk, int $from, int $to, array $defined, array &$issues, string $file): void
{
    $reads = [];
    $skip = false;
    for ($i = $from; $i < $to; $i++) {
        $t = $tk[$i];
        $prev = $tk[$i - 1] ?? [null, null, 0];
        if ($t[0] === T_FUNCTION || $t[0] === T_FN) {
            $open = $i + 1;
            while ($open < $to && $tk[$open][0] !== '(') $open++;
            $close = uv_close($tk, $open);
            $params = [];
            for ($k = $open; $k < $close; $k++) if ($tk[$k][0] === T_VARIABLE) $params[] = $tk[$k][1];
            if ($t[0] === T_FN) { foreach ($params as $p) $defined[$p] = true; $i = $close; continue; }
            $k = $close + 1;
            if ($k < $to && $tk[$k][0] === T_USE) {
                $uclose = uv_close($tk, $k + 1);
                for ($u = $k + 1; $u < $uclose; $u++) if ($tk[$u][0] === T_VARIABLE) {
                    $params[] = $tk[$u][1];
                    // A by-reference capture creates the variable here; a by-value capture reads it.
                    if (uv_amp($tk[$u - 1])) $defined[$tk[$u][1]] = true;
                    else $reads[$tk[$u][1]] ??= $tk[$u][2];
                }
                $k = $uclose + 1;
            }
            while ($k < $to && $tk[$k][0] !== '{' && $tk[$k][0] !== ';') $k++;
            if ($k < $to && $tk[$k][0] === '{') {
                $body = uv_close($tk, $k);
                uv_scope($tk, $k + 1, $body, array_fill_keys($params, true), $issues, $file);
                $i = $body;
            } else {
                $i = $k; // abstract or interface method
            }
            continue;
        }
        if (in_array($t[0], [T_CLASS, T_TRAIT, T_INTERFACE, T_ENUM], true) && $prev[0] !== T_DOUBLE_COLON) {
            $k = $i + 1;
            while ($k < $to && $tk[$k][0] !== '{') { if ($tk[$k][0] === T_VARIABLE && !in_array($tk[$k][1], UV_ALWAYS, true)) $reads[$tk[$k][1]] ??= $tk[$k][2]; $k++; }
            $body = uv_close($tk, $k);
            uv_functions($tk, $k + 1, $body, $issues, $file);
            $i = $body;
            continue;
        }
        if ($t[0] === '$' || ($t[0] === T_STRING && in_array(strtolower($t[1]), UV_SKIP_SCOPE, true) && ($tk[$i + 1][0] ?? null) === '(')
            || in_array($t[0], [T_EVAL, T_INCLUDE, T_REQUIRE], true)) {
            $skip = true;
        }
        if ($t[0] === T_GLOBAL || $t[0] === T_STATIC && ($tk[$i + 1][0] ?? null) === T_VARIABLE) {
            for ($k = $i + 1; $k < $to && $tk[$k][0] !== ';'; $k++) if ($tk[$k][0] === T_VARIABLE) $defined[$tk[$k][1]] = true;
            continue;
        }
        if ($t[0] === T_CATCH || $t[0] === T_AS) {
            $end = $t[0] === T_CATCH ? uv_close($tk, $i + 1) : $i + 1;
            if ($t[0] === T_AS) { $depth = 0; for ($end = $i + 1; $end < $to; $end++) { $v = $tk[$end][0]; if ($v === '(' || $v === '[') $depth++; elseif ($v === ']') $depth--; elseif ($v === ')') { if ($depth-- === 0) break; } } }
            for ($k = $i + 1; $k < $end; $k++) if ($tk[$k][0] === T_VARIABLE) $defined[$tk[$k][1]] = true;
            continue;
        }
        if ($t[0] === T_LIST || ($t[0] === '[' && !in_array($prev[0], [T_VARIABLE, ']', T_STRING, T_CONSTANT_ENCAPSED_STRING, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR], true))) {
            $close = uv_close($tk, $t[0] === T_LIST ? $i + 1 : $i);
            if (in_array($tk[$close + 1][0] ?? null, ['='], true)) {
                for ($k = $i; $k < $close; $k++) if ($tk[$k][0] === T_VARIABLE) $defined[$tk[$k][1]] = true;
            }
            continue;
        }
        if ($t[0] !== T_VARIABLE || in_array($t[1], UV_ALWAYS, true)) continue;
        if ($prev[0] === T_DOUBLE_COLON || $prev[0] === T_OBJECT_OPERATOR || $prev[0] === T_NULLSAFE_OBJECT_OPERATOR) continue; // static property
        // Assignment, including through array offsets: $a = ..., $a[...] = ..., $a[] = ...
        $k = $i + 1;
        while (($tk[$k][0] ?? null) === '[') $k = uv_close($tk, $k) + 1;
        if (in_array($tk[$k][0] ?? null, UV_ASSIGN, true) || uv_amp($prev)) { $defined[$t[1]] = true; continue; }
        // A call argument may be filled by reference (preg_match's matches, exec's output).
        if (in_array($prev[0], ['(', ','], true) && in_array($tk[$i + 1][0] ?? null, [')', ','], true)) {
            $j = $i - 1; $depth = 0;
            for (; $j >= $from; $j--) { $v = $tk[$j][0]; if ($v === ')' || $v === ']') $depth++; elseif ($v === '(' || $v === '[') { if ($depth-- === 0) break; } }
            if ($j >= $from && $tk[$j][0] === '(' && in_array($tk[$j - 1][0] ?? null, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_VARIABLE, ')', ']'], true)) { $defined[$t[1]] = true; continue; }
        }
        // isset/empty/unset never read an undefined variable unsafely
        $j = $i - 1; $depth = 0;
        for (; $j >= $from; $j--) { $v = $tk[$j][0]; if ($v === ')') $depth++; elseif ($v === '(') { if ($depth-- === 0) break; } elseif ($v === ';' || $v === '{') break; }
        if ($j >= $from && $tk[$j][0] === '(' && in_array($tk[$j - 1][0] ?? null, [T_ISSET, T_EMPTY, T_UNSET], true)) continue;
        // ?? reads safely only for the left operand's existence
        $reads[$t[1]] ??= $t[2];
    }
    if ($skip) return;
    foreach ($reads as $name => $line) if (!isset($defined[$name])) $issues[] = "$file:$line: $name is read but never assigned in its function";
}

function uv_file(string $file, array &$issues): void
{
    $tk = uv_tokens((string)file_get_contents($file));
    // File-level code is skipped: walk it only to find function and closure scopes.
    uv_functions($tk, 0, count($tk), $issues, $file);
}

function uv_functions(array $tk, int $from, int $n, array &$issues, string $file): void
{
    for ($i = $from; $i < $n; $i++) {
        if ($tk[$i][0] !== T_FUNCTION) continue;
        $open = $i + 1;
        while ($open < $n && $tk[$open][0] !== '(') $open++;
        $close = uv_close($tk, $open);
        $params = [];
        for ($k = $open; $k < $close; $k++) if ($tk[$k][0] === T_VARIABLE) $params[] = $tk[$k][1];
        $k = $close + 1;
        if ($k < $n && $tk[$k][0] === T_USE) { $u = uv_close($tk, $k + 1); for ($m = $k + 1; $m < $u; $m++) if ($tk[$m][0] === T_VARIABLE) $params[] = $tk[$m][1]; $k = $u + 1; }
        while ($k < $n && $tk[$k][0] !== '{' && $tk[$k][0] !== ';') $k++;
        if ($k < $n && $tk[$k][0] === '{') { $body = uv_close($tk, $k); uv_scope($tk, $k + 1, $body, array_fill_keys($params, true), $issues, $file); $i = $body; }
        else $i = $k;
    }
}

$files = array_slice($argv, 1);
if (!$files) {
    exec('git ls-files -z -- "*.php"', $listed, $status);
    if ($status !== 0) { fwrite(STDERR, "undefined-variables: git ls-files failed\n"); exit(2); }
    $files = array_filter(explode("\0", implode('', $listed)), fn($f) => $f !== '' && !preg_match('#(^|/)(vendor|node_modules)/#', $f));
}
$issues = [];
foreach ($files as $file) uv_file($file, $issues);
foreach ($issues as $issue) fwrite(STDERR, $issue . "\n");
if ($issues) { fwrite(STDERR, count($issues) . " undefined variable read(s); PHP would read null and only warn\n"); exit(1); }
echo count($files) . " PHP files: no variable read without an assignment in its function\n";
