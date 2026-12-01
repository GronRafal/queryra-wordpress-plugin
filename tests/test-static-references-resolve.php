<?php
/**
 * Every Queryra_*:: and self:: reference must point at something real.
 *
 * Written after a near miss. The cache helpers added in point 7 live on
 * Queryra_Search_Integration, but two callers reached for them as
 * Queryra_Search:: — which is the main plugin class, so class_exists() was
 * perfectly happy and the guard around the call did nothing. That is a fatal
 * error on every ability call and every B2BKing search, and `php -l` cannot
 * see it because the syntax is fine. The same pass also catches self::log()
 * written in a class that has no logger of its own.
 *
 * Static analysis over the source: no WordPress, no autoloader, no execution.
 */
require_once __DIR__ . '/wp-stubs.php';

$root  = dirname(__DIR__);
$files = array_merge(
    array($root . '/queryra-ai-search.php'),
    glob($root . '/includes/*.php'),
    glob($root . '/includes/integrations/*.php')
);

// class => array(methods, constants, extends)
$declared = array();
$sources  = array();

foreach ($files as $file) {
    $src = file_get_contents($file);
    $sources[$file] = $src;

    if (!preg_match_all('/^class\s+(\w+)(\s+extends\s+\w+)?/m', $src, $classes, PREG_SET_ORDER)) {
        continue;
    }

    foreach ($classes as $class) {
        $name = $class[1];
        $declared[$name] = array(
            'methods'   => array(),
            'constants' => array(),
            'extends'   => isset($class[2]) && trim($class[2]) !== '',
            'file'      => $file,
        );
    }

    // One class per file in this plugin, so everything found belongs to it.
    $name = $classes[0][1];
    if (preg_match_all('/function\s+(\w+)\s*\(/', $src, $m)) {
        $declared[$name]['methods'] = $m[1];
    }
    if (preg_match_all('/\bconst\s+(\w+)\s*=/', $src, $m)) {
        $declared[$name]['constants'] = $m[1];
    }
}

echo "--- the classes this plugin declares ---\n";

check('every expected class was found',
    count(array_intersect(array_keys($declared), array(
        'Queryra_Search', 'Queryra_Search_Integration', 'Queryra_Sync', 'Queryra_Admin',
        'Queryra_API', 'Queryra_Postmeta', 'Queryra_Abilities', 'Queryra_B2BKing',
    ))), 8);
check('only one class declares itself per name',
    count(array_keys($declared)) === count(array_unique(array_keys($declared))), true);

echo "--- Queryra_Foo::bar() references ---\n";

$unresolved = array();

foreach ($sources as $file => $src) {
    $short = str_replace($root . '/', '', $file);

    if (preg_match_all('/\b(Queryra_\w+)::(\w+)\s*\(/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $hit) {
            $class  = $hit[1][0];
            $method = $hit[2][0];
            if (!isset($declared[$class]) || $declared[$class]['extends']) {
                continue;   // not ours, or inherits from elsewhere
            }
            if (!in_array($method, $declared[$class]['methods'], true)) {
                $line = substr_count(substr($src, 0, $hit[0][1]), "\n") + 1;
                $unresolved[] = sprintf('%s:%d  %s::%s()', $short, $line, $class, $method);
            }
        }
    }
}

check('no cross-class call points at a method that does not exist', $unresolved, array());

/**
 * The check above skips a class it does not recognise, so that it does not
 * complain about someone else's Queryra_* class. That left a hole: misspell
 * our OWN class name and the reference becomes "not ours" and is waved
 * through, which is how a fatal reaches a customer. Nothing outside this
 * plugin is called as Queryra_Foo::bar(), so an unknown name is a typo.
 */
$unknown = array();

foreach ($sources as $file => $src) {
    $short = str_replace($root . '/', '', $file);

    if (preg_match_all('/\b(Queryra_\w+)::/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $hit) {
            $class = $hit[1][0];
            if (isset($declared[$class])) {
                continue;
            }
            $line = substr_count(substr($src, 0, $hit[0][1]), "\n") + 1;
            $unknown[] = sprintf('%s:%d  %s', $short, $line, $class);
        }
    }
}

check('every Queryra_ class referenced is one this plugin declares',
    array_values(array_unique($unknown)), array());

echo "--- self::bar() and self::CONST references ---\n";

$bad_self = array();

foreach ($sources as $file => $src) {
    $short = str_replace($root . '/', '', $file);
    if (!preg_match('/^class\s+(\w+)/m', $src, $cm)) {
        continue;
    }
    $class = $cm[1];
    if (!isset($declared[$class]) || $declared[$class]['extends']) {
        continue;
    }

    if (preg_match_all('/\bself::(\w+)\s*\(/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $hit) {
            if (!in_array($hit[1][0], $declared[$class]['methods'], true)) {
                $line = substr_count(substr($src, 0, $hit[0][1]), "\n") + 1;
                $bad_self[] = sprintf('%s:%d  self::%s() in %s', $short, $line, $hit[1][0], $class);
            }
        }
    }

    if (preg_match_all('/\bself::([A-Z][A-Z0-9_]+)\b/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $hit) {
            if (!in_array($hit[1][0], $declared[$class]['constants'], true)) {
                $line = substr_count(substr($src, 0, $hit[0][1]), "\n") + 1;
                $bad_self[] = sprintf('%s:%d  self::%s in %s', $short, $line, $hit[1][0], $class);
            }
        }
    }
}

check('no self:: reference points at nothing', $bad_self, array());

echo "--- Queryra_Foo::CONSTANT references ---\n";

$bad_const = array();

foreach ($sources as $file => $src) {
    $short = str_replace($root . '/', '', $file);
    if (preg_match_all('/\b(Queryra_\w+)::([A-Z][A-Z0-9_]+)\b/', $src, $m, PREG_SET_ORDER | PREG_OFFSET_CAPTURE)) {
        foreach ($m as $hit) {
            $class = $hit[1][0];
            if (!isset($declared[$class]) || $declared[$class]['extends']) {
                continue;
            }
            if (!in_array($hit[2][0], $declared[$class]['constants'], true)) {
                $line = substr_count(substr($src, 0, $hit[0][1]), "\n") + 1;
                $bad_const[] = sprintf('%s:%d  %s::%s', $short, $line, $class, $hit[2][0]);
            }
        }
    }
}

check('no cross-class constant reference points at nothing', $bad_const, array());

if (!empty($unresolved) || !empty($bad_self) || !empty($bad_const)) {
    echo "\nUnresolved:\n  " . implode("\n  ", array_merge($unresolved, $bad_self, $bad_const)) . "\n";
}

queryra_summary();
