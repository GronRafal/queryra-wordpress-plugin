<?php
/**
 * Bootstrap for tests that exercise ONE class in isolation.
 *
 * The real plugin file is not loaded, so Queryra_API is a placeholder and the
 * class under test gets Queryra_Fake_API injected instead. Tests that need the
 * whole plugin use bootstrap-plugin.php.
 */

require_once __DIR__ . '/wp-stubs.php';

/** Stands in for the real API client; tests inject a fake instead. */
class Queryra_API {}

/** Records every delete and answers from a per-ID script. */
class Queryra_Fake_API {
    public $calls = array();
    private $plan;

    /** @param array $plan post ID => 'ok' | '404' | 'fail' (default 'ok') */
    public function __construct($plan = array()) { $this->plan = $plan; }

    public function delete_record($record_id) {
        $this->calls[] = $record_id;
        $id  = (int) str_replace('wp-', '', $record_id);
        $how = isset($this->plan[$id]) ? $this->plan[$id] : 'ok';

        if ($how === '404')  { return new WP_Error('http_404', 'Not Found', array('status' => 404)); }
        if ($how === 'fail') { return new WP_Error('http_500', 'Server Error', array('status' => 500)); }
        return array('ok' => true);
    }
}

// --- the code under test ---------------------------------------------------

require_once __DIR__ . '/../includes/class-queryra-sync.php';

/** A Queryra_Sync whose API client is the fake above. */
function queryra_sync_with_fake_api($plan = array()) {
    $sync = new Queryra_Sync();
    $prop = new ReflectionProperty('Queryra_Sync', 'api');
    $prop->setAccessible(true);
    $fake = new Queryra_Fake_API($plan);
    $prop->setValue($sync, $fake);
    return array($sync, $fake);
}

/**
 * Call a private or protected method.
 *
 * The class comes from the object when there is one, so this works for any
 * plugin class and not just the one the caller happened to have in mind. Pass
 * null for a static method on Queryra_Sync.
 */
function queryra_call($object, $method, $args = array()) {
    $class = is_object($object) ? get_class($object) : 'Queryra_Sync';
    $ref   = new ReflectionMethod($class, $method);
    $ref->setAccessible(true);
    return $ref->invokeArgs(is_object($object) ? $object : null, $args);
}
