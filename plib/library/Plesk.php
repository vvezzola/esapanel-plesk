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
     * @throws Modules_Esapanel_Exception
     */
    private function call(string $request): SimpleXMLElement
    {
        $answer = pm_ApiRpc::getService()->call($request);

        if (! $answer instanceof SimpleXMLElement) {
            throw new Modules_Esapanel_Exception('Plesk did not answer its API.');
        }

        if (isset($answer->system->status) && (string) $answer->system->status === 'error') {
            throw new Modules_Esapanel_Exception('Plesk refused a request of its API: ' . (string) $answer->system->errtext);
        }

        return $answer;
    }
}
