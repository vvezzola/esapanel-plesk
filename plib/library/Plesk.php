<?php

/**
 * What the extension reads from Plesk, through its XML API: the server, the service plans of the administrator, the
 * customers and the subscriptions. Only names, addresses and states: never the passwords Plesk returns with them.
 */
class Modules_Esapanel_Plesk
{
    /**
     * The state of the server for the synchronization.
     *
     * @return array{server_guid: string, plans: array<string, array{guid: string, name: string}>, customers: array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>, subscriptions: array<int, array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}>}
     */
    public function snapshot(): array
    {
        return [
            'server_guid' => $this->serverGuid(),
            'plans' => $this->plans(),
            'customers' => $this->customers(),
            'subscriptions' => $this->subscriptions(),
        ];
    }

    public function serverGuid(): string
    {
        return (string) $this->call('<server><get><gen_info/></get></server>')->server->get->result->gen_info->server_guid;
    }

    /**
     * The service plans of the administrator: those of the resellers are not linked in the first version.
     *
     * @return array<string, array{guid: string, name: string}>
     */
    public function plans(): array
    {
        $plans = [];

        foreach ($this->call('<service-plan><get><filter/></get></service-plan>')->{'service-plan'}->get->result as $result) {
            if ((string) $result->status !== 'ok' || (string) $result->{'owner-login'} !== 'admin') {
                continue;
            }

            $plans[(string) $result->guid] = ['guid' => (string) $result->guid, 'name' => (string) $result->name];
        }

        return $plans;
    }

    /**
     * @return array<int, array{id: int, login: string, name: string, email: string, active: bool, owner: string}>
     */
    public function customers(): array
    {
        $customers = [];

        foreach ($this->call('<customer><get><filter/><dataset><gen_info/></dataset></get></customer>')->customer->get->result as $result) {
            if ((string) $result->status !== 'ok') {
                continue;
            }

            $info = $result->data->gen_info;
            $name = trim((string) $info->cname) !== '' ? trim((string) $info->cname) : trim((string) $info->pname);
            $customers[(int) $result->id] = [
                'id' => (int) $result->id,
                'login' => (string) $info->login,
                'name' => $name,
                'email' => trim((string) $info->email),
                'active' => (int) $info->status === 0,
                'owner' => (string) $info->{'owner-login'},
            ];
        }

        return $customers;
    }

    /**
     * The subscriptions (webspaces), with the plan they follow: none when the subscription is custom.
     *
     * @return array<int, array{id: int, name: string, owner_id: int, active: bool, plan_guid: string}>
     */
    public function subscriptions(): array
    {
        $subscriptions = [];

        foreach ($this->call('<webspace><get><filter/><dataset><gen_info/><subscriptions/></dataset></get></webspace>')->webspace->get->result as $result) {
            if ((string) $result->status !== 'ok') {
                continue;
            }

            $info = $result->data->gen_info;
            $subscriptions[(int) $result->id] = [
                'id' => (int) $result->id,
                'name' => (string) $info->name,
                'owner_id' => (int) $info->{'owner-id'},
                'active' => (int) $info->status === 0,
                'plan_guid' => (string) ($result->data->subscriptions->subscription->plan->{'plan-guid'} ?? ''),
            ];
        }

        return $subscriptions;
    }

    /**
     * The domains of Plesk whose zone is served by Plesk as primary and switched on: subscriptions, added domains,
     * subdomains with a zone of their own, domain aliases. Each with the subscription it belongs to and the address its
     * records point to. A domain whose zone cannot be read stops the whole reading: never half a list.
     *
     * @return array<string, array{key: string, name: string, webspace_id: int, address: string, parent: string|null, parent_name: string|null}> by name (parent and parent_name: the key and the name of the domain of an alias)
     *
     * @throws Modules_Esapanel_Exception
     */
    public function domains(): array
    {
        $domains = [];

        foreach ($this->call('<webspace><get><filter/><dataset><gen_info/></dataset></get></webspace>')->webspace->get->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);
            $domains['site:' . (int) $result->id] = ['name' => strtolower((string) $result->data->gen_info->name), 'webspace_id' => (int) $result->id, 'address' => (string) $result->data->gen_info->dns_ip_address];
        }

        foreach ($this->call('<site><get><filter/><dataset><gen_info/></dataset></get></site>')->site->get->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);
            $info = $result->data->gen_info;
            $domains['site:' . (int) $result->id] = ['name' => strtolower((string) $info->name), 'webspace_id' => (int) $info->{'webspace-id'}, 'address' => (string) $info->dns_ip_address];
        }

        foreach ($this->call('<site-alias><get><filter/></get></site-alias>')->{'site-alias'}->get->result as $result) {
            if ($this->nothingFound($result)) {
                continue;
            }

            $this->ok($result);
            $parent = $domains['site:' . (int) $result->info->{'site-id'}] ?? null;

            if ($parent !== null) {
                $domains['alias:' . (int) $result->id] = ['name' => strtolower((string) $result->info->name), 'webspace_id' => $parent['webspace_id'], 'address' => $parent['address'], 'parent' => 'site:' . (int) $result->info->{'site-id'}, 'parent_name' => $parent['name']];
            }
        }

        $active = [];

        foreach (['site' => 'site-id', 'alias' => 'site-alias-id'] as $kind => $tag) {
            $ids = [];

            foreach (array_keys($domains) as $key) {
                if (strpos($key, $kind . ':') === 0) {
                    $ids[] = '<' . $tag . '>' . (int) substr($key, strlen($kind) + 1) . '</' . $tag . '>';
                }
            }

            if ($ids === []) {
                continue;
            }

            foreach ($this->call('<dns><get><filter>' . implode('', $ids) . '</filter></get></dns>')->dns->get->result as $result) {
                $this->ok($result);
                $key = $kind . ':' . (int) $result->{$tag};

                if (isset($domains[$key]) && (string) $result->zone_type === 'master' && (string) $result->zone_status === 'enabled') {
                    // The values of the domain win: an alias keeps its parent.
                    $active[$domains[$key]['name']] = $domains[$key] + ['key' => $key, 'parent' => null, 'parent_name' => null];
                }
            }
        }

        ksort($active);

        return $active;
    }

    /**
     * The name servers written in the zones of some domains (their NS records at the top of the zone).
     *
     * @param  array<string, array{key: string, name: string, webspace_id: int, address: string, parent: string|null, parent_name: string|null}>  $domains  as domains() gives them
     * @return array<string, list<string>> by name of the domain, the names of the servers without the final dot
     *
     * @throws Modules_Esapanel_Exception
     */
    public function nameServers(array $domains): array
    {
        // The records of an alias are those of its domain, with the name of the alias: Plesk reads them by domain only.
        $sites = [];

        foreach ($domains as $domain) {
            $source = $domain['parent'] ?? $domain['key'];
            $sites[(int) substr($source, strlen('site:'))] = true;
        }

        $byHost = [];

        if ($sites !== []) {
            $filter = implode('', array_map(function (int $id) {
                return '<site-id>' . $id . '</site-id>';
            }, array_keys($sites)));

            foreach ($this->call('<dns><get_rec><filter>' . $filter . '</filter></get_rec></dns>')->dns->get_rec->result as $result) {
                // A zone without records is not an error; any other refusal stops the reading: NSP decides on it.
                if ($this->nothingFound($result)) {
                    continue;
                }

                $this->ok($result);

                if ((string) $result->data->type === 'NS') {
                    $byHost[strtolower(rtrim((string) $result->data->host, '.'))][] = strtolower(rtrim((string) $result->data->value, '.'));
                }
            }
        }

        $servers = [];

        foreach ($domains as $domain) {
            $servers[$domain['name']] = $byHost[$domain['parent_name'] ?? $domain['name']] ?? [];
        }

        return $servers;
    }

    /**
     * The addresses allowed to transfer the zones of Plesk.
     *
     * @return list<string>
     *
     * @throws Modules_Esapanel_Exception
     */
    public function transferAddresses(): array
    {
        $hosts = [];

        foreach ($this->call('<dns><get_acl><filter/></get_acl></dns>')->dns->get_acl->result->host as $host) {
            $hosts[] = (string) $host;
        }

        return $hosts;
    }

    /**
     * @param  list<string>  $addresses
     *
     * @throws Modules_Esapanel_Exception
     */
    public function allowTransfer(array $addresses): void
    {
        if ($addresses !== []) {
            $this->changeAcl('add_to_acl', $addresses);
        }
    }

    /**
     * @param  list<string>  $addresses
     *
     * @throws Modules_Esapanel_Exception
     */
    public function disallowTransfer(array $addresses): void
    {
        if ($addresses !== []) {
            $this->changeAcl('remove_from_acl', $addresses);
        }
    }

    /**
     * @param  list<string>  $addresses
     *
     * @throws Modules_Esapanel_Exception
     */
    private function changeAcl(string $operation, array $addresses): void
    {
        $hosts = implode('', array_map(function (string $address) {
            return '<host>' . htmlspecialchars($address, ENT_XML1) . '</host>';
        }, $addresses));

        foreach ($this->call('<dns><' . $operation . '><filter>' . $hosts . '</filter></' . $operation . '></dns>')->dns->{$operation}->result as $result) {
            $this->ok($result);
        }
    }

    /**
     * The answer of Plesk to a list that is empty: "object not found" (1013).
     */
    private function nothingFound(SimpleXMLElement $result): bool
    {
        return (string) $result->status !== 'ok' && (int) $result->errcode === 1013;
    }

    /**
     * @throws Modules_Esapanel_Exception
     */
    private function ok(SimpleXMLElement $result): void
    {
        if ((string) $result->status !== 'ok') {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: ' . (string) $result->errtext);
        }
    }

    /**
     * @throws Modules_Esapanel_Exception
     */
    private function call(string $request): SimpleXMLElement
    {
        try {
            $answer = pm_ApiRpc::getService()->call($request);
        } catch (Exception $exception) {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: ' . $exception->getMessage());
        }

        if (! $answer instanceof SimpleXMLElement) {
            throw Modules_Esapanel_Exception::plesk('Plesk did not answer its API.');
        }

        if (isset($answer->system->status) && (string) $answer->system->status === 'error') {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: ' . (string) $answer->system->errtext);
        }

        return $answer;
    }
}
