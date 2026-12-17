# opentibbstack/core

The OpenTibbStack framework core. It provides tenancy, accounts and access control, encryption and search, audit, and the developer layer (MVC plus procedural pages). Anything specific to patients, files or AI lives in a module, never here.

Applications and modules extend the core through its published contracts. Nobody edits this package; it is upgraded with `composer update`.

## Published surface

A class is public API if it sits in one of the namespaces listed in decision 0014 section 2. Everything else in this package is internal and may change in a patch release.

| What | Names | Notes |
| --- | --- | --- |
| Permissions | `Contracts\Permission`, `Contracts\ProvidesPermissions`, `Contracts\PermissionRegistry`, `Enums\PermissionNameRefusal`, `Exceptions\PermissionNameRefused`, `Exceptions\DuplicatePermission`, `Exceptions\PermissionOwnerMismatch`, `Exceptions\UnknownPermission`, `Exceptions\PermissionRegistrySealed` | A module declares its permissions by implementing `ProvidesPermissions` and registering it with the `PermissionRegistry` resolved from the container, from its own service provider. The implementation behind the contract is internal. The registry holds no grants: it answers only which permissions exist. |

## Licence

Mozilla Public License 2.0. See the `LICENSE` file at the root of the repository. Every source file in this package carries the MPL 2.0 header.