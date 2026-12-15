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

## Requirements

- Plesk Obsidian 18.0.61 or later, on Linux. Windows is not tried yet.
- An Esapanel with a Provider licence and the modules to use.

## Install

Build the archive and install it on the Plesk server:

```sh
scripts/build.sh
plesk bin extension --install dist/esapanel-plesk-<version>.zip
```

## Licence

MIT, see [LICENSE](LICENSE).
