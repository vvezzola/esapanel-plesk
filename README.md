# Esapanel for Plesk

The Plesk extension of [Esapanel](https://esapanel.com): it connects a Plesk server to an Esapanel, so that the subscriptions of Plesk get the services of the Esapanel.

**Status: in development, not ready for use.**

## What it does

- One extension for every module of Esapanel. It shows only the services that the connected Esapanel offers, and nothing is switched on until the administrator of Plesk activates it.
- The customers, resellers and subscriptions of Plesk follow into the Esapanel, with the service plans of Plesk linked to the plans of Esapanel.
- It needs an Esapanel with a Provider licence.

The modules come one at a time:

| Module | What it does in Plesk | State |
|---|---|---|
| NSP (Name Server) | Secondary DNS for the domains the administrator chooses | in development |
| WFP (Web File) | The FTP storage of a subscription, over FTPS, set to an account of the Esapanel | planned |

## Connect an Esapanel

1. In the Esapanel, in **Organization › API accounts**, create an account for the Plesk server with the role **Hosting panel** and the address of the Plesk server in its allowed addresses, then create its key. The account must belong to the administrator of the Esapanel.
2. In Plesk, open **Extensions › Esapanel › Connect an Esapanel** and write the address of the Esapanel and the key. The key is kept encrypted.
3. Link the service plans of the administrator of Plesk to the plans of the Esapanel.

From then on, every 5 minutes (or with **Synchronize now**):

- a subscription of Plesk with a linked plan gets its subscription in the Esapanel, with the linked plan, under the same customer;
- a customer of Plesk with the email of a customer the Esapanel already has waits for the choice of the administrator: link it to that customer, or create a new one;
- suspension follows Plesk both ways; a subscription removed from Plesk, or moved to a plan no longer linked, is only suspended in the Esapanel, and its data stay until it is deleted there;
- names and emails changed in Plesk change in the Esapanel.

New customers cannot sign in to the Esapanel unless the setting **Customers can sign in to the Esapanel** is on: then they receive an email to choose their password.

Not in this version: the customers of the resellers of Plesk, and the subscriptions of the administrator of Plesk.

## Requirements

- Plesk Obsidian 18.0.61 or later, on Linux. Windows is not tried yet.
- An Esapanel with a Provider licence and the modules to use.

## Install

Build the archive and install it on the Plesk server:

```sh
scripts/build.sh
plesk bin extension --install dist/esapanel-plesk-<version>.zip
```

## Tests

The parts that do not need Plesk have their tests, run with PHP 8.1 or later:

```sh
php tests/run.php
```

## Licence

MIT, see [LICENSE](LICENSE).
