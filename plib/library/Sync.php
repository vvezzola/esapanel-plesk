<?php

/**
 * Plesk commands, the Esapanel follows: the subscriptions of Plesk with a linked service plan get their subscription
 * in the Esapanel, with the linked plan, under the same customer: one for each module switched on (Modules). The extension keeps the correspondence; in the
 * Esapanel every object carries a reference to the Plesk object (`external_ref`), so that a lost correspondence is
 * found again instead of creating a double. The reference is enough: an Idempotency-Key would bring back for a day a
 * refusal whose cause the administrator has already removed.
 *
 * - A customer of Plesk with the email of a customer that the reseller of the server already has is not created: the
 *   administrator chooses whether to link it to that customer or to create a new one. A customer that comes from this
 *   same Plesk is never offered: two customers of Plesk would share one, and their subscriptions with it.
 * - Suspension follows Plesk both ways; a subscription removed from Plesk, or moved to a plan that is not linked, is
 *   only suspended in the Esapanel: its data stay until the administrator deletes it there.
 * - This Plesk server has its own reseller in the Esapanel, the owner of the API account. Every customer and every
 *   reseller of Plesk is a customer of that reseller, each with its own subscriptions: the customers of a reseller of
 *   Plesk too, apart from it.
 * - The subscriptions of the administrator of Plesk are own subscriptions of the reseller of the server.
 */
class Modules_Esapanel_Sync
{
    /**
     * The id Plesk gives to its administrator, owner of its own subscriptions: its XML API gives no owner (0) for them.
     */
    public const PLESK_ADMIN_ID = 1;

    /** @var int The reseller of this server in the Esapanel, which the API account belongs to. */
    private $serverResellerId;

    /** @var Modules_Esapanel_Store */
    private $store;

    /** @var Modules_Esapanel_Connections */
    private $connections;

    /** @var Modules_Esapanel_Client */
    private $client;

    /** @var string */
    private $prefix;

    /** @var Modules_Esapanel_Modules */
    private $modules;

    /** @var string the connection of this run */
    private $id;

    /** @var array<string, string> what to do with each module in this run */
    private $modes = [];

    /** @var array{customers: array<int, int>, customer_info: array<int, array{name: string, email: string}>, subscriptions: array<int, array<string, array{id: int, plan: int, label: string, suspended_by_us: bool, gone: bool, modules: list<string>}>>, pending: array<int, array{candidate: int, candidate_name: string, name: string, email: string}>, decisions: array<int, int|string>} */
    private $map;

    /** @var array{at: string, customers_created: int, subscriptions_created: int, updated: int, suspended: int, reactivated: int, pending: int, errors: list<string>} */
    private $report;

    public function __construct(Modules_Esapanel_Store $store, Modules_Esapanel_Connections $connections)
    {
        $this->store = $store;
        $this->connections = $connections;
        $this->modules = new Modules_Esapanel_Modules($store);
    }

    /**
     * Bring the Esapanel of a connection in line with Plesk.
     *
     * @param  array{server_guid: string, customers: array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>, subscriptions: array<int, array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}>}  $plesk
     * @return array{at: string, customers_created: int, subscriptions_created: int, updated: int, suspended: int, reactivated: int, pending: int, errors: list<string>}
     *
     * @throws Modules_Esapanel_Exception when the Esapanel cannot be reached at all, or was connected with another kind of account
     */
    public function run(string $id, array $plesk): array
    {
        $this->id = $id;
        $this->modes = [];
        $this->serverResellerId = (int) $this->connections->ofReseller($id)['customer_id'];
        $this->client = $this->connections->client($id);
        $this->prefix = 'plesk:' . $plesk['server_guid'] . ':';
        $this->map = $this->modules->map($id);
        $this->report = ['at' => gmdate('c'), 'customers_created' => 0, 'subscriptions_created' => 0, 'updated' => 0, 'suspended' => 0, 'reactivated' => 0, 'pending' => 0, 'errors' => []];
        $links = $this->modules->links($id);

        // A customer chosen again, or removed from Plesk, has no question open any more.
        $this->map['pending'] = [];

        try {
            foreach ($plesk['subscriptions'] as $subscription) {
                try {
                    $this->subscription($subscription, $plesk['customers'], $links);
                } catch (Modules_Esapanel_Exception $exception) {
                    if ($exception->stopsTheRun()) {
                        throw $exception;
                    }

                    $this->report['errors'][] = $subscription['name'] . ': ' . $exception->getMessage();
                }
            }

            foreach ($this->map['subscriptions'] as $pleskId => $entries) {
                if (isset($plesk['subscriptions'][$pleskId])) {
                    continue;
                }

                foreach ($entries as $module => $mapped) {
                    if ($mapped['gone']) {
                        continue;
                    }

                    try {
                        $this->suspend($pleskId, (string) $module);
                        $this->map['subscriptions'][$pleskId][$module]['gone'] = true;
                    } catch (Modules_Esapanel_Exception $exception) {
                        if ($exception->status() === 404) {
                            unset($this->map['subscriptions'][$pleskId][$module]);
                        } else {
                            $this->report['errors'][] = $mapped['label'] . ': ' . $exception->getMessage();
                        }
                    }
                }
            }
        } finally {
            $this->report['pending'] = count($this->map['pending']);
            $this->store->set('map.' . $id, $this->map);
            $this->store->set('report.' . $id, $this->report);
        }

        return $this->report;
    }

    /**
     * The customers of Plesk waiting for the choice of the administrator: link to the customer of the Esapanel with
     * the same email, or create a new one.
     *
     * @return array<int, array{candidate: int, candidate_name: string, name: string, email: string}>
     */
    public function pending(string $id): array
    {
        return (array) (($this->store->get('map.' . $id, [])['pending'] ?? []));
    }

    /**
     * The choice of the administrator for a customer of Plesk: the id of the customer of the Esapanel to link it to, or
     * "new" to create one. It applies at the next synchronization.
     *
     * @param  int|string  $choice
     */
    public function decide(string $id, int $pleskCustomerId, $choice): void
    {
        $map = $this->store->get('map.' . $id, []) + ['decisions' => [], 'pending' => []];
        $map['decisions'][$pleskCustomerId] = $choice === 'new' ? 'new' : (int) $choice;
        unset($map['pending'][$pleskCustomerId]);
        $this->store->set('map.' . $id, $map);
    }

    /**
     * The subscriptions of the Esapanel for a subscription of Plesk: one for each plan chosen among the modules.
     *
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     * @param  array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>  $customers
     * @param  array<string, array<string, int>>  $links
     *
     * @throws Modules_Esapanel_Exception
     */
    private function subscription(array $subscription, array $customers, array $links): void
    {
        $pleskId = $subscription['id'];
        $wanted = $this->wanted($subscription, $links);

        foreach ($this->map['subscriptions'][$pleskId] ?? [] as $module => $mapped) {
            if (isset($wanted[$module]) || $mapped['gone']) {
                continue;
            }

            if ($this->mode((string) $module) === 'left') {
                // Not used from Plesk any more, or not yet: only the suspension follows.
                $this->followSuspension($subscription, (string) $module);
            } else {
                $this->suspend($pleskId, (string) $module);
                $this->map['subscriptions'][$pleskId][$module]['gone'] = true;
            }
        }

        if ($wanted === []) {
            return;
        }

        if ($subscription['owner_id'] === self::PLESK_ADMIN_ID || $subscription['owner_id'] === 0) {
            // Of the administrator of Plesk: own subscriptions of the reseller of the server.
            $customerId = $this->serverResellerId;
        } else {
            $customer = $customers[$subscription['owner_id']] ?? null;

            if ($customer === null) {
                throw Modules_Esapanel_Exception::plesk('its customer was not found in Plesk.');
            }

            $customerId = $this->customer($customer);
        }

        if ($customerId === null) {
            return;
        }

        foreach ($wanted as $module => $want) {
            $mapped = $this->map['subscriptions'][$pleskId][$module] ?? null;

            if ($mapped === null || $mapped['gone']) {
                $this->createSubscription($subscription, $customerId, (string) $module, $want['plan'], $want['modules']);
            } else {
                $this->map['subscriptions'][$pleskId][$module]['modules'] = $want['modules'];
                $this->align($subscription, (string) $module, $want['plan']);
            }
        }
    }

    /**
     * The plans a subscription of Plesk should have in the Esapanel, by the module they are kept under: the same plan
     * chosen for more modules is one. A subscription already there keeps its place when the modules of its plan change.
     *
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     * @param  array<string, array<string, int>>  $links
     * @return array<string, array{plan: int, modules: list<string>}>
     */
    private function wanted(array $subscription, array $links): array
    {
        $byPlan = [];

        foreach ($links as $module => $plans) {
            if (isset($plans[$subscription['plan_guid']]) && $this->mode((string) $module) === 'on') {
                $byPlan[$plans[$subscription['plan_guid']]][] = (string) $module;
            }
        }

        $wanted = [];

        foreach ($byPlan as $planId => $modules) {
            sort($modules);
            $place = $modules[0];

            foreach ($this->map['subscriptions'][$subscription['id']] ?? [] as $module => $mapped) {
                $leftWithThisPlan = $mapped['plan'] === $planId && $this->mode((string) $module) === 'left';

                if (! $mapped['gone'] && (in_array($module, $modules, true) || $leftWithThisPlan)) {
                    $place = (string) $module;

                    break;
                }
            }

            $wanted[$place] = ['plan' => $planId, 'modules' => $modules];
        }

        return $wanted;
    }

    private function mode(string $module): string
    {
        return $this->modes[$module] ?? ($this->modes[$module] = $this->modules->mode($this->id, $module));
    }

    /**
     * The customer of the Esapanel for a customer of Plesk; null while the administrator has to choose.
     *
     * @param  array{id: int, login: string, name: string, email: string, active: bool, owner: string}  $customer
     *
     * @throws Modules_Esapanel_Exception
     */
    private function customer(array $customer): ?int
    {
        $pleskId = $customer['id'];
        $reference = $this->prefix . 'customer:' . $pleskId;

        if (isset($this->map['customers'][$pleskId])) {
            $this->updateCustomer($customer, $this->map['customers'][$pleskId]);

            return $this->map['customers'][$pleskId];
        }

        $found = $this->client->call('GET', 'customers', null, ['external_ref' => $reference]);

        if ($found !== []) {
            return $this->remember($customer, (int) $found[0]['id']);
        }

        $decision = $this->map['decisions'][$pleskId] ?? null;

        if (is_int($decision)) {
            $existing = $this->client->call('GET', 'customers/' . $decision);
            $this->client->call('PUT', 'customers/' . $decision, $this->customerBody($existing, ['external_ref' => $reference]));

            return $this->remember($customer, $decision);
        }

        if ($customer['email'] === '') {
            throw Modules_Esapanel_Exception::plesk('its customer ' . $customer['login'] . ' has no email in Plesk.');
        }

        if ($decision !== 'new') {
            $same = array_values(array_filter($this->client->call('GET', 'customers', null, ['email' => $customer['email']]), function (array $candidate) {
                return strpos((string) ($candidate['external_ref'] ?? ''), $this->prefix) !== 0;
            }));

            if ($same !== []) {
                $this->map['pending'][$pleskId] = ['candidate' => (int) $same[0]['id'], 'candidate_name' => (string) $same[0]['name'], 'name' => $customer['name'], 'email' => $customer['email']];

                return null;
            }
        }

        $access = (bool) ($this->store->get('settings', [])['customer_access'] ?? false);
        $body = [
            'name' => $customer['name'],
            'email' => $customer['email'],
            'external_ref' => $reference,
            'owner_name' => $customer['name'],
            'owner_username' => $this->username($customer['login'], $pleskId),
            'owner_email' => $customer['email'],
            'password_mode' => $access ? 'link' : 'password',
        ];

        if (! $access) {
            // Nobody knows this password: the customer reaches the Esapanel only when the administrator gives access.
            $password = bin2hex(random_bytes(20)) . 'Aa1!';
            $body['password'] = $password;
            $body['password_confirmation'] = $password;
        }

        $created = $this->client->call('POST', 'customers', $body);
        $this->report['customers_created']++;

        return $this->remember($customer, (int) $created['id']);
    }

    /**
     * @param  array{id: int, login: string, name: string, email: string, active: bool, owner: string}  $customer
     */
    private function remember(array $customer, int $esapanelId): int
    {
        $this->map['customers'][$customer['id']] = $esapanelId;
        $this->map['customer_info'][$customer['id']] = ['name' => $customer['name'], 'email' => $customer['email']];

        return $esapanelId;
    }

    /**
     * A name or an email changed in Plesk changes in the Esapanel too.
     *
     * @param  array{id: int, login: string, name: string, email: string, active: bool, owner: string}  $customer
     *
     * @throws Modules_Esapanel_Exception
     */
    private function updateCustomer(array $customer, int $esapanelId): void
    {
        $known = $this->map['customer_info'][$customer['id']] ?? null;

        if ($known !== null && $known['name'] === $customer['name'] && $known['email'] === $customer['email']) {
            return;
        }

        $existing = $this->client->call('GET', 'customers/' . $esapanelId);
        $changes = ['name' => $customer['name']];

        if ($customer['email'] !== '') {
            $changes['email'] = $customer['email'];
        }

        $this->client->call('PUT', 'customers/' . $esapanelId, $this->customerBody($existing, $changes));
        $this->remember($customer, $esapanelId);
        $this->report['updated']++;
    }

    /**
     * The body of a change of a customer: the Esapanel wants all its data, so the current ones with the changes.
     *
     * @param  array<string, mixed>  $existing
     * @param  array<string, mixed>  $changes
     * @return array<string, mixed>
     */
    private function customerBody(array $existing, array $changes): array
    {
        $fields = ['company_name', 'name', 'vat_number', 'tax_code', 'email', 'website', 'telephone', 'fax', 'street', 'city', 'stateprov', 'zipcode', 'country', 'notes', 'external_ref', 'status'];
        $body = [];

        foreach ($fields as $field) {
            if (array_key_exists($field, $existing)) {
                $body[$field] = $existing[$field];
            }
        }

        return $changes + $body;
    }

    /**
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     * @param  list<string>  $modules
     *
     * @throws Modules_Esapanel_Exception
     */
    private function createSubscription(array $subscription, int $customerId, string $module, int $planId, array $modules): void
    {
        $pleskId = $subscription['id'];
        $reference = $this->prefix . 'subscription:' . $pleskId . ':' . $module;
        $current = $this->existing($pleskId, $module, $reference);

        if ($current !== null) {
            $this->map['subscriptions'][$pleskId][$module] = [
                'id' => (int) $current['id'], 'plan' => (int) ($current['service_plan']['id'] ?? 0), 'label' => (string) ($current['label'] ?? ''),
                'suspended_by_us' => ($current['status'] ?? '') === 'suspended', 'gone' => false, 'modules' => $modules,
            ];
            $this->align($subscription, $module, $planId);

            return;
        }

        $created = $this->client->call('POST', 'subscriptions', [
            'customer_id' => $customerId,
            'service_plan_id' => $planId,
            'label' => $subscription['name'],
            'external_ref' => $reference,
        ]);

        $this->map['subscriptions'][$pleskId][$module] = ['id' => (int) $created['id'], 'plan' => $planId, 'label' => $subscription['name'], 'suspended_by_us' => false, 'gone' => false, 'modules' => $modules];
        $this->report['subscriptions_created']++;

        if (! $subscription['active']) {
            $this->suspend($pleskId, $module);
        }
    }

    /**
     * The subscription the Esapanel already has for a subscription of Plesk and a module. Before the 0.5.0 the reference
     * had no module: such a subscription belongs to the modules of its plan.
     *
     * @return array<string, mixed>|null
     *
     * @throws Modules_Esapanel_Exception
     */
    private function existing(int $pleskId, string $module, string $reference): ?array
    {
        $found = $this->client->call('GET', 'subscriptions', null, ['external_ref' => $reference]);

        if ($found !== []) {
            return $found[0];
        }

        $found = $this->client->call('GET', 'subscriptions', null, ['external_ref' => $this->prefix . 'subscription:' . $pleskId]);

        if ($found === [] || ! in_array($module, $this->modules->modulesOf($this->id, (int) ($found[0]['service_plan']['id'] ?? 0)), true)) {
            return null;
        }

        foreach ($this->map['subscriptions'][$pleskId] ?? [] as $other => $mapped) {
            if ($other !== $module && $mapped['id'] === (int) $found[0]['id']) {
                return null;
            }
        }

        return $found[0];
    }

    /**
     * The plan, the name and the suspension of a subscription follow Plesk.
     *
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     *
     * @throws Modules_Esapanel_Exception
     */
    private function align(array $subscription, string $module, int $planId): void
    {
        $pleskId = $subscription['id'];
        $mapped = $this->map['subscriptions'][$pleskId][$module];

        if ($mapped['plan'] !== $planId) {
            $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/plan', ['service_plan_id' => $planId, 'overuse_accepted' => true]);
            $this->map['subscriptions'][$pleskId][$module]['plan'] = $planId;
            $this->report['updated']++;
        }

        if ($mapped['label'] !== $subscription['name']) {
            $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/services', ['label' => $subscription['name']]);
            $this->map['subscriptions'][$pleskId][$module]['label'] = $subscription['name'];
            $this->report['updated']++;
        }

        $this->followSuspension($subscription, $module);
    }

    /**
     * @param  array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}  $subscription
     *
     * @throws Modules_Esapanel_Exception
     */
    private function followSuspension(array $subscription, string $module): void
    {
        $pleskId = $subscription['id'];
        $mapped = $this->map['subscriptions'][$pleskId][$module];

        if (! $subscription['active']) {
            $this->suspend($pleskId, $module);
        } elseif ($mapped['suspended_by_us']) {
            $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/status', ['status' => 'active']);
            $this->map['subscriptions'][$pleskId][$module]['suspended_by_us'] = false;
            $this->report['reactivated']++;
        }
    }

    /**
     * @throws Modules_Esapanel_Exception
     */
    private function suspend(int $pleskId, string $module): void
    {
        $mapped = $this->map['subscriptions'][$pleskId][$module];

        if ($mapped['suspended_by_us']) {
            return;
        }

        $this->client->call('PUT', 'subscriptions/' . $mapped['id'] . '/status', ['status' => 'suspended']);
        $this->map['subscriptions'][$pleskId][$module]['suspended_by_us'] = true;
        $this->report['suspended']++;
    }

    /**
     * The username of the Owner in the Esapanel: from the login of Plesk, with a short mark of the server and of the
     * customer so that two servers with the same login do not clash.
     */
    private function username(string $login, int $pleskId): string
    {
        $base = preg_replace('/[^a-z0-9._-]+/', '-', strtolower($login));
        $base = trim((string) $base, '-._');

        return substr('p-' . ($base === '' ? 'customer' : $base), 0, 80) . '-' . substr(sha1($this->prefix . $pleskId), 0, 6);
    }
}
