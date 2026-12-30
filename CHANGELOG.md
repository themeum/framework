# Changelog

All notable changes to this project are documented in this file.

The format is based on [Keep a Changelog](https://keepachangelog.com/en/1.1.0/),
and this project adheres to [Semantic Versioning](https://semver.org/spec/v2.0.0.html).

## [3.5.0]

### Added

- Nested transactions. `DB::begin_transaction()` inside an open transaction now
  creates a savepoint (`SAVEPOINT trans{n}`); the matching `commit()` releases
  it and `rollback()` returns to it. A single-level transaction sends exactly
  the same SQL as before.
- `DB::transaction(Closure $callback)` runs the closure in a transaction,
  rolls back and rethrows on any `Throwable`, and returns the closure's value.
- `DB::after_commit(callable $callback)` runs a callback after the outermost
  commit, or at once when no transaction is open. A failing callback is logged.
- `DB::transaction_level()`, and an optional `$to_level` on `DB::rollback()`.
- The queue worker rolls back any transaction a job left open, and logs it,
  before it writes the job record.
- `Route::when(callable $condition)` lets a path-matched site route decline a
  request. With `ROUTING_PARSE_REQUEST` a falsy condition leaves the WordPress
  query untouched, so the next route or WordPress itself handles the request;
  with `ROUTING_REWRITE_RULES` it gives a 404. See
  [docs/routing-examples.md](docs/routing-examples.md).

### Changed

- **An outer rollback now also removes the work of an inner transaction**, even
  one that already committed. Before, a nested `begin_transaction()` sent a
  second `START TRANSACTION`, which silently committed the outer work.
- The outermost `commit()` throws a `RuntimeException` and rolls back when a
  savepoint of the transaction was lost (deadlock, DDL), instead of reporting
  success. See [docs/transactions.md](docs/transactions.md).

## [3.4.2]

### Fixed

- `QueryBuilder` no longer raises "strtolower(): Passing null to parameter #1"
  on PHP 8.1+ when a `where`-style method is called without an operator, as in a
  nested `where(function ($query) { ... })`. The operator and value check now
  skips non-string operators, which can never match the operator list.

## [3.4.1]

### Fixed

- `Option::get()` no longer returns another site's value after `switch_to_blog()`.
  The in-memory option cache was keyed by option name only, so once a value was
  cached for one site, every other site in the same request got that value. This
  affected the framework's own migration and installed-version bookkeeping when a
  plugin loops over sites (for example on network activation): later sites could
  skip their migrations and be saved with the first site's migration list. The
  cache is now keyed by site ID. A subclass that reads the protected static
  `OptionManager::$cache` directly will see the new
  `[site_id][option_name]` shape.

## [3.4.0]

### Added

- Added `Option::get_site()`, `set_site()` and `delete_site()` for network options.
  They wrap `get_site_option()`, `update_site_option()` and `delete_site_option()`,
  apply the app prefix the same way as `get()`/`set()`/`delete()` (pass
  `$with_prefix = false` for core names such as `active_sitewide_plugins`), and
  work on a single site too, where WordPress stores them in `wp_options`. They do
  not use the manager's in-memory cache, so a network option never shadows a
  per-site option of the same name.

## [3.3.5]

### Added

- `Framework\Wordpress\ActionHook` and `Framework\Wordpress\FilterHook` fire and
  register WordPress hooks with clearer names: `ActionHook::fire()` /
  `ActionHook::add()` and `FilterHook::apply()` / `FilterHook::add()`. Each one
  passes its arguments straight to `do_action()`, `add_action()`,
  `apply_filters()` or `add_filter()` and returns what that function returns.

### Changed

- The framework now fires and registers its own hooks through `ActionHook` and
  `FilterHook`. The hooks and their arguments are the same. The callback must be
  callable when it is registered, and the priority and accepted-args count must
  be integers. This matters for a `HookSubscriber` whose `get_priority()` or
  `get_args_count()` returns something that is not an integer (for example
  `null`): `HookServiceProvider` now throws a `TypeError` for it.
- **Breaking:** the view path filter is renamed from `framework/view/path` to
  `{prefix}view_path`, built from the app's `use_prefix()` value (for example
  `kirki_view_path`). The old name was the same for every plugin that bundles
  the framework, so one plugin's callback also changed another plugin's view
  paths. The old name is no longer applied. Move callbacks to
  `app()->prefix() . 'view_path'`.

## [3.3.4]

### Added

- `Request` can now set headers, so middleware can attach them for the
  controller: `set_header()`, `with_headers()`, `remove_header()` and
  `has_header()`. Values are stored as strings, `null` removes a header, and
  server parameters (and so `ip()`) are never changed.
- `Framework\Contracts\Request` declares the four new methods. A class that
  implements the contract directly, rather than extending `Http\Request`, must
  add them.

## [3.3.3]

### Changed

- Validating large wildcard payloads is much faster. A product with 180
  variants (5,956 keys after expansion) went from about 950 ms to about 58 ms.
  Each rule entry is now parsed once, however many keys its `*` expands to.
  Every expanded key still gets its own rule instances, so `get_rules()` returns
  separate (cloned) instances per key; a rule object passed on a wildcard key
  used to be the same object for every key.
- A `Validator` runs its rules once. `passes()`, `fails()`, `validate()` and
  `validated()` reuse the stored outcome until `set_value()` or `sometimes()`
  (when it adds rules) changes what is checked. A subclass that writes
  `$this->data` or `$this->rules` directly must call `reset_outcome()`.
- Default messages are no longer looked up again for every check when the
  validator has no custom messages, and `MessagesBag::get()` no longer rebuilds
  the message table on each call. A custom rule whose default messages depend
  on the field name, value or data must override `sync_custom_messages()`.

### Fixed

- `validate()` ran every rule twice.
- Calling `fails()` and then `passes()` reported every error twice.
- Overriding one message in `config/messages.php` replaced its whole group, so
  every other default in it (for example every other `validator` message) came
  back empty. App messages are now merged recursively.

## [3.3.2]

### Fixed

- Route controllers are now built by the application container. Constructor
  dependencies follow the same rules as action-method parameters: bindings,
  singletons, interfaces bound in the container, and default values for scalar
  parameters. Previously `Route` built controllers with its own injector, which
  ignored the container. A singleton injected into the constructor was then a
  different object from the same singleton injected into the action, a bound
  interface failed with `Class "..." does not exist`, a scalar parameter failed
  even when it had a default, and unbound services were shared between unrelated
  controllers. A controller is now built fresh on each dispatch; bind it with
  `app()->singleton()` to share one instance. `Route::make()` keeps its signature
  and delegates to the container. The protected static cache it used is removed:
  `Route::$instances`, `cache()`, `is_cached()` and `get_cached()`. See
  `docs/routing-examples.md`.

## [3.3.1]

### Added

- A per-store `version_scoped` cache setting (default `false`). A store with
  `'version_scoped' => true` starts cold when the application version changes:
  the first request on the new version that uses the store flushes it once,
  through the ordinary `flush()`, so superseded entries are still queued for the
  scheduled sweep. A store with no recorded version counts as changed. Turn it on
  for stores that hold values whose shape your own code produces, so that an
  update never reads an entry written in the previous release's shape. Every
  `database` store, and every `file` store on the default path, shares one
  namespace, so scoping one flushes all of them. See `docs/cache.md`.

## [3.3.0]

### Added

- `Http::pool()` sends many HTTP requests concurrently through WordPress's bundled
  `WpOrg\Requests` transport, in batches of a configurable `concurrency` (default 10).
  Pooled requests keep the full fluent request API and the WordPress HTTP API
  behaviour: default-argument filters, `http_request_args`, `pre_http_request`,
  URL safety checks, proxy, `http_api_debug` and `http_response`. A failed request
  returns a `Response` that wraps a `WP_Error` and does not affect the others.
  See `docs/http-client.md`.

### Fixed

- `Response::failed()` now returns `true` when the request failed with a `WP_Error`.
  It previously returned `false`, because the status read as `0`.
