# 0014 — Architecture layers, public model API and boundary enforcement

Status: Agreed
Date: 2026-12-02
Affects: 0009, 0013

Recorded by an AI coder at Max's explicit instruction, as an exception to `AGENTS.md` rule 2. Max approved the contents, including the two revisions in "History" below, before this file was written. It fixes the layer map that Phase 0 task T4b enforces and the public surface that every later phase builds on.

## Decision

### 1. Models are public API

Core models are published classes, not hidden behind a registry or repository contracts:

- `OpenTibbStack\Core\Models\Landlord\*` — central (landlord) models.
- `OpenTibbStack\Core\Models\Tenant\*` — tenant models.

Modules follow the same pattern:

- `OpenTibbStack\Modules\<Name>\Models\Landlord\*`
- `OpenTibbStack\Modules\<Name>\Models\Tenant\*`

Field encryption, audit and tenant scoping live on the models themselves, through casts and traits, not in a layer of indirection in front of them.

There is no model registry and there are no repository contracts. Apps and modules use the model classes directly.

Models are versioned exactly like `Contracts` (`AGENTS.md` section 10): a change to a published model's public surface — class name, namespace, relation names, accessor names, casts that change a returned type — needs a proposal.

### 2. Public surface of a package

A class is public API if it sits in one of these namespaces:

| Group | Core | Module `<Name>` |
| --- | --- | --- |
| Contracts | `OpenTibbStack\Core\Contracts\*` | `OpenTibbStack\Modules\<Name>\Contracts\*` |
| Facades | `…\Facades\*` | `…\Facades\*` |
| Events | `…\Events\*` | `…\Events\*` |
| Enums | `…\Enums\*` | `…\Enums\*` |
| Exceptions | `…\Exceptions\*` | `…\Exceptions\*` |
| Casts | `…\Casts\*` | `…\Casts\*` |
| Model traits and scopes | `…\Models\Concerns\*` | `…\Models\Concerns\*` |
| Landlord models | `…\Models\Landlord\*` | `…\Models\Landlord\*` |
| Tenant models | `…\Models\Tenant\*` | `…\Models\Tenant\*` |

Casts and `Models\Concerns` are public because a model outside the package cannot be built without them: an app or module model that stores personal data needs the framework's encrypted casts, its audit trait and its tenant scope.

Everything else in a package is internal and may be changed in a patch release.

Global helper functions shipped by core are public API too. They are not class-like, so the layer checker cannot see calls to them; they are covered by tests instead. This is a known gap, recorded here on purpose.

### 3. Layers

Twelve layers, each matched on the class namespace. A class belongs to exactly one layer.

| Layer | Namespace |
| --- | --- |
| `CorePublic` | `OpenTibbStack\Core\{Contracts,Facades,Events,Enums,Exceptions,Casts,Models\Concerns}\*` |
| `CoreLandlordModels` | `OpenTibbStack\Core\Models\Landlord\*` |
| `CoreTenantModels` | `OpenTibbStack\Core\Models\Tenant\*` |
| `CoreInternal` | everything else under `OpenTibbStack\Core\*` |
| `Ui` | `OpenTibbStack\Ui\*` |
| `ModulePublic` | `OpenTibbStack\Modules\<Name>\{Contracts,Facades,Events,Enums,Exceptions,Casts,Models\Concerns}\*` |
| `ModuleLandlordModels` | `OpenTibbStack\Modules\<Name>\Models\Landlord\*` |
| `ModuleTenantModels` | `OpenTibbStack\Modules\<Name>\Models\Tenant\*` |
| `ModuleInternal` | everything else under `OpenTibbStack\Modules\*` |
| `AppLandlord` | `App\Landlord\*` |
| `AppTenant` | `App\Tenant\*` |
| `App` | everything else under `App\*` |

`App\Landlord` and `App\Tenant` are an optional convention for app code that works on one side only. An app is never required to create those folders.

### 4. Ruleset

| Layer | May depend on |
| --- | --- |
| `CorePublic` | `CoreLandlordModels`, `CoreTenantModels` |
| `CoreLandlordModels` | `CorePublic`, `CoreInternal` |
| `CoreTenantModels` | `CorePublic`, `CoreInternal` |
| `CoreInternal` | `CorePublic`, `CoreLandlordModels`, `CoreTenantModels` |
| `Ui` | `CorePublic` |
| `ModulePublic` | `CorePublic`, `ModuleLandlordModels`, `ModuleTenantModels` |
| `ModuleLandlordModels` | `CorePublic`, `CoreLandlordModels`, `ModulePublic` |
| `ModuleTenantModels` | `CorePublic`, `CoreTenantModels`, `ModulePublic` |
| `ModuleInternal` | `CorePublic`, `CoreLandlordModels`, `CoreTenantModels`, `Ui`, `ModulePublic`, `ModuleLandlordModels`, `ModuleTenantModels` |
| `AppLandlord` | `CorePublic`, `CoreLandlordModels`, `ModulePublic`, `ModuleLandlordModels`, `Ui` |
| `AppTenant` | `CorePublic`, `CoreTenantModels`, `ModulePublic`, `ModuleTenantModels`, `Ui` |
| `App` | `CorePublic`, `CoreLandlordModels`, `CoreTenantModels`, `ModulePublic`, `ModuleLandlordModels`, `ModuleTenantModels`, `Ui`, `AppLandlord`, `AppTenant` |

What this gives:

- `CoreInternal` is reachable only from core. `AGENTS.md` rule 24 holds for modules, for the UI package and for apps.
- `Ui` sees `CorePublic` only. Components take contracts, enums and view data, never models.
- A module's landlord models never see tenant models, and the reverse, at layer level.
- The app layer may use both sides of the model API, including from plain `App\*`. Mixing them inside one class is stopped by the per-class rule in section 5, not by the layer map.

### 5. Enforcement

Two checkers, both run by the full check command.

**Deptrac** enforces section 4. Layers are static names, so Deptrac cannot tell module A from module B, and it allows dependencies inside one layer. That leaves two gaps, closed by custom PHPStan rules:

**`ots.moduleBoundary`** — a class in `OpenTibbStack\Modules\A\*` may reference a class in `OpenTibbStack\Modules\B\*` (where `B` is a different module) only if the referenced class sits in B's public surface (section 2). The module name is read from the namespace at analysis time, so the rule covers modules that do not exist yet, including third-party ones.

**`ots.landlordTenantMix`** — one class never references both a landlord model and a tenant model (`AGENTS.md` rule 6). This covers `CoreInternal`, `ModuleInternal` and every `App` layer, which the layer map has to leave open.

The only exemption from `ots.landlordTenantMix` is `OpenTibbStack\Core\Tenancy\*`, which is the code that resolves and switches tenants and therefore has to hold a landlord tenant record and a tenant model in the same class. No other namespace is exempt, and the exemption is not widened without a proposal.

Neither checker is relaxed with a baseline, an `ignoreErrors` entry or an inline ignore comment.

Both rules live in `skeleton/tools/phpstan/` for now, under the namespace `OpenTibbStack\Analysis\*`, and apply to the skeleton and to the packages. Apps built on OTS do not inherit them yet; shipping them from core as a published PHPStan extension belongs to Phase 6, and needs core to take a development dependency on PHPStan, which is not approved yet.

### 6. Fixtures

Every layer rule and every custom rule is proved by a fixture that trips it, in the style set by task T4a:

- `skeleton/tests/Architecture/Fixtures/Deptrac/` with its own Deptrac config, carrying `// EXPECT-VIOLATION: <FromLayer> on <ToLayer>` markers.
- `skeleton/tests/Architecture/Fixtures/Phpstan/` with its own PHPStan config, carrying `// EXPECT: <identifier>` markers.

Fixtures use the real namespaces so the collectors and rules see what they will see in production code. They are excluded from the Composer classmap and from the real analysis, and are never executed. `packages/` carries no placeholder classes: nothing lands there until a phase needs it.

The fixture set also proves the `ots.landlordTenantMix` exemption from both sides: a `Core\Tenancy` class that touches both sides reports nothing, and a near-identical class outside `Core\Tenancy` is reported.

## Why

- Published models with casts and traits on them are what a Laravel developer expects, and they keep encryption, audit and tenant scoping attached to the data rather than to a service that a caller can forget to use.
- A registry or repository layer in front of models would have been one more contract to version, one more place to bypass, and no extra isolation: the isolation comes from the connection, the scope and the checkers.
- The layer map is coarse by nature. Naming the gaps and closing them with two per-class rules is honest and testable; pretending one layer per module scales is not.
- Allowing the app layer both model sides keeps ordinary app code simple, while the per-class rule keeps the thing that actually matters: one class, one side.

## Rules for coders

- Put a new core or module model under `Models\Landlord\` or `Models\Tenant\`. Never both, never elsewhere.
- Never reference a landlord model and a tenant model from the same class. If you think you must, you are writing tenancy plumbing, which belongs in core, or you need two classes.
- Reach another package only through its public surface (section 2). Reaching an internal class is a failed task even if it is `public`.
- Changing a published model's surface, or the lists in sections 2, 3 and 4, needs a proposal.
- A new layer rule or custom rule ships with a fixture that trips it.

## Consequences

- Published models are frozen surface. Renaming one, or a relation on one, is a major version change.
- `Ui` cannot take models. Components that need record data take contracts, enums, DTOs or arrays assembled by the caller.
- Core has to keep its internals genuinely internal, because nothing outside core can import them even temporarily.
- Core helper functions are enforced by tests only, until a function-level collector is added.
- Apps get the two custom rules only when they run the skeleton's analysis config, until Phase 6 ships them from core.

## History

- 2026-12-02: first version. Replaces the model registry and repository-contract sketch considered during T4b planning, on Max's instruction. Revised before approval to make casts and `Models\Concerns` public, to let plain `App` use both model sides, and to fix `Core\Tenancy\*` as the only mix exemption.
