<?php

/**
 * The parts of Plesk that NSP reads and changes, in memory.
 */
class FakePlesk
{
    /** @var array<string, array{key: string, name: string, webspace_id: int, address: string}> */
    public $domains = [];

    /** @var list<string> */
    public $acl = [];

    /** @var bool */
    public $broken = false;

    public function add(string $name, int $webspaceId, string $address = '203.0.113.10'): void
    {
        $this->domains[$name] = ['key' => 'site:' . (count($this->domains) + 1), 'name' => $name, 'webspace_id' => $webspaceId, 'address' => $address, 'parent_name' => null];
        ksort($this->domains);
    }

    /**
     * @return array<string, array{key: string, name: string, webspace_id: int, address: string}>
     */
    public function domains(): array
    {
        if ($this->broken) {
            throw Modules_Esapanel_Exception::plesk('Plesk refused a request of its API: broken');
        }

        return $this->domains;
    }

    /**
     * @return list<string>
     */
    public function transferAddresses(): array
    {
        return $this->acl;
    }

    /**
     * @param  list<string>  $addresses
     */
    public function allowTransfer(array $addresses): void
    {
        $this->acl = array_values(array_unique(array_merge($this->acl, $addresses)));
    }

    /**
     * @param  list<string>  $addresses
     */
    public function disallowTransfer(array $addresses): void
    {
        $this->acl = array_values(array_diff($this->acl, $addresses));
    }
}
