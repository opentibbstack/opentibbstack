# opentibbstack/core

The OpenTibbStack framework core. It provides tenancy, accounts and access control, encryption and search, audit, and the developer layer (MVC plus procedural pages). Anything specific to patients, files or AI lives in a module, never here.

Applications and modules extend the core through its published contracts. Nobody edits this package; it is upgraded with `composer update`.

## Licence

Mozilla Public License 2.0. See the `LICENSE` file at the root of the repository. Every source file in this package carries the MPL 2.0 header.