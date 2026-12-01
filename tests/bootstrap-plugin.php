<?php
/**
 * Bootstrap for tests that need the real plugin, not one class in isolation.
 *
 * Loads queryra-ai-search.php from its own directory so its relative requires
 * resolve, which also pulls in the real Queryra_API — so this bootstrap must
 * not stub that class. Loading the file runs get_instance(), whose hook
 * registrations land on the no-op add_action/add_filter stubs.
 */

require_once __DIR__ . '/wp-stubs.php';
require_once __DIR__ . '/../queryra-ai-search.php';

/** Call a private or protected method on any plugin class. */
function queryra_call_on($class, $method, $args = array(), $object = null) {
    $ref = new ReflectionMethod($class, $method);
    $ref->setAccessible(true);
    return $ref->invokeArgs($object, $args);
}
