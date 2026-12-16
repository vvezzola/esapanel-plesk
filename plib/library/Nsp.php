<?php

/**
 * NSP, the secondary DNS of the Esapanel, for the domains of Plesk the administrator chooses (NSP 04, N3).
 *
 * - Switched off until the administrator activates it; activating it puts no domain on the secondary. Switching it
 *   off is a pause: activated again, the domains chosen before go back, and the page says which before activating.
 * - Every minute the extension reads the zones of Plesk and sends, for each subscription of the Esapanel with NSP, the
 *   whole list of its chosen domains whose zone Plesk serves as primary and switched on, with their addresses: when
 *   the list changed, when the administrator saves the choice, again after 15 minutes when the Esapanel refused some
 *   zones, and in any case once a day. If Plesk cannot be read, nothing is sent: never half a list.
 * - A domain no longer chosen, or deleted in Plesk, leaves the list: the Esapanel switches it off, with its copy of 30
 *   days. The records do not pass through the extension: the secondary transfers the zones from Plesk.
 * - The only change in Plesk: the addresses of the secondary among those allowed to transfer the zones, added when
 *   needed and removed when NSP is switched off.
 */
class Modules_Esapanel_Nsp
{
    /**
     * Seconds after which the same list is sent again, and after which the addresses of the secondary are read again.
     */
    public const RESEND_AFTER = 86400;

    public const SECONDARY_REFRESH = 3600;

    /**
     * Seconds after which a list with refused zones is sent again: the refusal may have gone (a limit raised, a zone
     * moved between subscriptions).
     */
    public const RETRY_REFUSED = 900;

    /** @var Modules_Esapanel_Store */
    private $store;

    /** @var Modules_Esapanel_Connections */
    private $connections;

    public function __construct(Modules_Esapanel_Store $store, Modules_Esapanel_Connections $connections)
    {
        $this->store = $store;
        $this->connections = $connections;
    }

    /**
     * What the extension keeps about NSP for a connection.
     *
     * @return array{active: bool, auto_add: bool, chosen: array<string, bool>, known: array<string, bool>|null, sent: array<int, array{hash: string, at: int, zones: int}>, acl_added: list<string>, secondary: array{addresses: list<string>, name_server: string, host: string, at: int}|null, results: array<int, array<string, mixed>>, report: array<string, mixed>|null}
     */
    public function state(string $id): array
    {
        return (array) $this->store->get('nsp.' . $id, []) + [
            'active' => false, 'auto_add' => false, 'chosen' => [], 'known' => null, 'sent' => [], 'acl_added' => [],
            'secondary' => null, 'results' => [], 'report' => null,
        ];
    }

    /**
     * Whether the Esapanel of a connection offers NSP.
     *
     * @throws Modules_Esapanel_Exception
     */
    public function offered(string $id): bool
    {
        return in_array('nsp', $this->connections->find($id)['modules'], true);
    }

    public function activate(string $id): void
    {
        $state = $this->state($id);
        // The domains seen before a pause stay known: with Add new domains by themselves, those created meanwhile go.
        $state['active'] = true;
        $this->save($id, $state);
    }

    /**
     * Switch NSP off: the addresses added in Plesk are removed; the zones on the Esapanel are withdrawn (switched off,
     * with the copy of 30 days) or left, answering until the expiry of their SOA.
     *
     * @param  object  $plesk  Modules_Esapanel_Plesk, or the same methods for the tests
     *
     * @throws Modules_Esapanel_Exception
     */
    public function deactivate(string $id, bool $withdraw, $plesk): void
    {
        $state = $this->state($id);

        if ($withdraw) {
            $client = $this->connections->client($id);

            foreach ($state['sent'] as $subscriptionId => $sent) {
                if ($sent['zones'] > 0) {
                    try {
                        $client->call('PUT', 'subscriptions/' . (int) $subscriptionId . '/nsp/secondary/zones', ['zones' => []]);
                    } catch (Modules_Esapanel_Exception $exception) {
                        if ($exception->status() !== 404) {
                            throw $exception;
                        }
                    }
                }
            }
        }

        $plesk->disallowTransfer($state['acl_added']);
        $state['active'] = false;
        $state['sent'] = [];
        $state['acl_added'] = [];
        $state['results'] = [];
        $this->save($id, $state);
    }

    /**
     * The domains chosen by the administrator, and whether new domains are added by themselves.
     *
     * @param  list<string>  $names
     */
    public function choose(string $id, array $names, bool $autoAdd): void
    {
        $state = $this->state($id);
        $state['chosen'] = [];

        foreach ($names as $name) {
            $state['chosen'][strtolower(trim($name))] = true;
        }

        $state['auto_add'] = $autoAdd;

        // Saving sends every list again at the next run, even unchanged: the administrator sees the answer now.
        foreach ($state['sent'] as $subscriptionId => $sent) {
            $state['sent'][$subscriptionId]['hash'] = '';
        }

        $this->save($id, $state);
    }

    /**
     * The domains chosen before that are still in Plesk, in a subscription with NSP: those that go back on the
     * secondary when NSP is activated again. Switching NSP off keeps the choice, as a pause.
     *
     * @param  array<string, array{key: string, name: string, webspace_id: int, address: string}>  $domains
     * @return list<string>
     */
    public function chosenBefore(string $id, array $domains): array
    {
        return array_keys(array_intersect_key($this->eligible($id, $domains), $this->state($id)['chosen']));
    }

    /**
     * The subscriptions of the Esapanel with NSP, by the id of the subscription of Plesk.
     *
     * @return array<int, array{id: int, label: string}>
     */
    public function subscriptions(string $id): array
    {
        $map = (array) $this->store->get('map.' . $id, []);
        $plans = (array) $this->store->get('plans.' . $id, []);
        $subscriptions = [];

        foreach ((array) ($map['subscriptions'] ?? []) as $pleskId => $mapped) {
            if (! $mapped['gone'] && in_array('nsp.dns', (array) ($plans[$mapped['plan']] ?? []), true)) {
                $subscriptions[(int) $pleskId] = ['id' => (int) $mapped['id'], 'label' => (string) $mapped['label']];
            }
        }

        return $subscriptions;
    }

    /**
     * The domains of Plesk that can go on the secondary: those of the subscriptions with NSP.
     *
     * @param  array<string, array{key: string, name: string, webspace_id: int, address: string}>  $domains
     * @return array<string, array{key: string, name: string, webspace_id: int, address: string}>
     */
    public function eligible(string $id, array $domains): array
    {
        $subscriptions = $this->subscriptions($id);

        return array_filter($domains, function (array $domain) use ($subscriptions) {
            return isset($subscriptions[$domain['webspace_id']]);
        });
    }

    /**
     * Send the lists that changed. The report counts the lists sent and keeps the errors.
     *
     * @param  object  $plesk  Modules_Esapanel_Plesk, or the same methods for the tests
     * @return array{at: string, sent: int, errors: list<string>}|null null when NSP is not active
     *
     * @throws Modules_Esapanel_Exception when Plesk cannot be read or the Esapanel does not answer
     */
    public function run(string $id, $plesk, ?int $now = null): ?array
    {
        $now = $now ?? time();
        $state = $this->state($id);

        if (! $state['active']) {
            return null;
        }

        $report = ['at' => gmdate('c', $now), 'sent' => 0, 'errors' => []];
        $client = $this->connections->client($id);
        $subscriptions = $this->subscriptions($id);
        $domains = $this->eligible($id, $plesk->domains());

        // The domains seen for the first time: chosen by themselves only when the administrator asked for it.
        if ($state['known'] === null) {
            $state['known'] = array_fill_keys(array_keys($domains), true);
        }

        foreach (array_keys($domains) as $name) {
            if (! isset($state['known'][$name])) {
                $state['known'][$name] = true;

                if ($state['auto_add']) {
                    $state['chosen'][$name] = true;
                }
            }
        }

        try {
            if ($subscriptions !== [] && ($state['secondary'] === null || $now - $state['secondary']['at'] >= self::SECONDARY_REFRESH)) {
                $server = $client->call('GET', 'subscriptions/' . reset($subscriptions)['id'] . '/nsp/secondary/server');
                $state['secondary'] = [
                    'addresses' => array_values((array) ($server['addresses'] ?? [])), 'name_server' => (string) ($server['name_server'] ?? ''),
                    'host' => (string) ($server['host'] ?? ''), 'at' => $now,
                ];
            }

            if ($state['secondary'] !== null) {
                $missing = array_values(array_diff($state['secondary']['addresses'], $plesk->transferAddresses()));
                $plesk->allowTransfer($missing);
                $state['acl_added'] = array_values(array_unique(array_merge($state['acl_added'], $missing)));
            }

            $lists = [];

            foreach ($subscriptions as $pleskId => $subscription) {
                $lists[$subscription['id']] = ['zones' => [], 'addresses' => []];
            }

            foreach ($domains as $name => $domain) {
                if (isset($state['chosen'][$name])) {
                    $subscriptionId = $subscriptions[$domain['webspace_id']]['id'];
                    $lists[$subscriptionId]['zones'][] = $name;
                    $lists[$subscriptionId]['addresses'][$domain['address']] = true;
                }
            }

            // A subscription that no longer has NSP gets an empty list once, so its zones are switched off.
            foreach ($state['sent'] as $subscriptionId => $sent) {
                if (! isset($lists[$subscriptionId])) {
                    $lists[$subscriptionId] = ['zones' => [], 'addresses' => [], 'last' => true];
                }
            }

            foreach ($lists as $subscriptionId => $list) {
                sort($list['zones']);
                $addresses = array_keys($list['addresses']);
                sort($addresses);
                $hash = sha1(json_encode([$list['zones'], $addresses]));
                $sent = $state['sent'][$subscriptionId] ?? null;

                if ($sent !== null && $sent['hash'] === $hash && $now - $sent['at'] < self::RESEND_AFTER) {
                    continue;
                }

                if ($sent === null && $list['zones'] === []) {
                    continue;
                }

                $body = ['zones' => $list['zones']];

                if ($addresses !== []) {
                    $body['addresses'] = $addresses;
                }

                try {
                    $answer = $client->call('PUT', 'subscriptions/' . $subscriptionId . '/nsp/secondary/zones', $body);
                    $refused = (array) ($answer['refused'] ?? []);
                    $state['results'][$subscriptionId] = ['at' => $now, 'refused' => $refused, 'error' => null];
                    $report['sent']++;

                    if (! empty($list['last'])) {
                        unset($state['sent'][$subscriptionId]);
                    } else {
                        // With refused zones, the same list goes again after RETRY_REFUSED instead of after a day.
                        $at = $refused === [] ? $now : $now - self::RESEND_AFTER + self::RETRY_REFUSED;
                        $state['sent'][$subscriptionId] = ['hash' => $hash, 'at' => $at, 'zones' => count($list['zones'])];
                    }
                } catch (Modules_Esapanel_Exception $exception) {
                    if ($exception->stopsTheRun()) {
                        throw $exception;
                    }

                    if (! empty($list['last']) && in_array($exception->status(), [403, 404], true)) {
                        unset($state['sent'][$subscriptionId]);
                    }

                    $state['results'][$subscriptionId] = ['at' => $now, 'refused' => [], 'error' => $exception->getMessage()];
                    $report['errors'][] = $exception->getMessage();
                }
            }
        } finally {
            $state['report'] = $report;
            $this->save($id, $state);
        }

        return $report;
    }

    /**
     * @param  array<string, mixed>  $state
     */
    private function save(string $id, array $state): void
    {
        $this->store->set('nsp.' . $id, $state);
    }
}
