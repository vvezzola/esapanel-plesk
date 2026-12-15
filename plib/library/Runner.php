<?php

/**
 * The synchronization of every connected Esapanel, one run at a time: the scheduled task (every 5 minutes) and the
 * button Synchronize now use it.
 */
class Modules_Esapanel_Runner
{
    /**
     * Synchronize every connection. Null when another run is in progress.
     *
     * @return array<string, array<string, mixed>>|null by connection, the report or the error
     */
    public static function runAll(): ?array
    {
        $lock = fopen(pm_Context::getVarDir() . 'sync.lock', 'c');

        if ($lock === false || ! flock($lock, LOCK_EX | LOCK_NB)) {
            return null;
        }

        try {
            $store = new Modules_Esapanel_Store();
            $connections = new Modules_Esapanel_Connections($store);
            $sync = new Modules_Esapanel_Sync($store, $connections);
            $results = [];

            if ($connections->all() === []) {
                return [];
            }

            $plesk = (new Modules_Esapanel_Plesk())->snapshot();

            foreach (array_keys($connections->all()) as $id) {
                try {
                    $results[$id] = $sync->run($id, $plesk);
                } catch (Modules_Esapanel_Exception $exception) {
                    $results[$id] = ['at' => gmdate('c'), 'failed' => $exception->getMessage()];
                    $store->set('report.' . $id, $results[$id]);
                }
            }

            return $results;
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }
}
