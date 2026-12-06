# Moodle plugin engineering rules

## Target and scope

- Develop this plugin for Moodle 5.3 on PHP 8.4. Check the relevant Moodle 5.3 API and the plugin-type contract before using a hook, callback, service, or tool.
- Follow the Moodle coding standard for naming, whitespace, file headers, PHPDoc, and framework entry points. Apply this file's stricter rules wherever Moodle permits the choice. Keep mandatory framework signatures and discovery paths exact. [Moodle coding style](https://moodledev.io/general/development/policies/codingstyle)
- Keep authorization, validation, and data integrity intact when applying style or size rules. Preserve required Moodle entry points and supported public contracts while tightening internal code.
- Use the existing checkout. Create a Git worktree only when explicitly requested. Keep changes in the plugin unless the task explicitly authorizes changes elsewhere.
- Identify the plugin type and Frankenstyle component name before adding entry points, capabilities, namespaces, tables, or integrations. Obtain those details from existing metadata or task requirements. Leave type-specific scaffolding until the component is established.
- Read the affected entry point, its callers, the relevant tests, and the Moodle API contract before editing. Include compatibility changes in the task scope when changing an externally consumed contract.

## Responsibilities and isolation

- Give each function, class, and module one reason to change. Name each function for one operation. Split code when it combines a decision with an unrelated side effect, mixes entry-point handling with business rules, or serves callers with different invariants.
- Minimize each function's scope, input, and dependencies. Pass the values the operation needs. Pass a Moodle object when its type or behavior is part of the operation's contract. Avoid passing a request, a whole record, or a container to supply a single field.
- Review functions that exceed roughly 30 executable lines or three levels of nesting. Split distinct responsibilities at meaningful boundaries. Keep a cohesive operation together when extraction would interrupt reading with trivial forwarding or add a new responsibility to another module.
- Use guard clauses for rejected inputs, missing records, and permission failures. Use explicit branches for cases with different business behavior. Use names that express predicates and outcomes. Keep boolean arguments for genuine options with obvious meaning at their call sites.
- Separate permission checks and input handling, business decisions, persistence, and output. Keep each entry point focused on coordinating its actual use case. Keep deterministic rules free of request state, database access, rendering, and implicit current time when those values can be supplied directly.
- Keep shared state and Moodle globals at the smallest practical boundary. Read `$DB`, `$USER`, `$CFG`, `$PAGE`, and `$OUTPUT` where their framework responsibilities belong. Pass the required value to code that only needs the result.
- Keep side effects visible in names, return values, and call order. Define ownership of commits, retries, locks, notifications, and external requests at the boundary that controls the operation. Keep the write and its invariants in one operation.
- Keep methods and properties private by default. Expose a public method only for a caller or a Moodle discovery contract. Keep internal classes out of the supported public API. Use `protected` for actual extension points with documented contracts.
- Integrate with other components through documented Moodle APIs. Isolate each integration at its existing call site or in a focused module when multiple meaningful calls belong together. Keep third-party payloads, Moodle request details, and database record shapes inside the modules that own them.
- Use the lowest necessary API surface. Read the fields you need, accept the narrowest useful parameter type, and return the smallest stable result the caller requires. Avoid dependency cycles and references between internal modules that only share a data format.

## Gate every additional abstraction

- Start with a direct typed function, concrete class, or documented Moodle API call. Reuse an existing abstraction when its contract matches the new behavior.
- Require five concrete answers before introducing an architectural layer, interface, abstract base class, wrapper, adapter, service locator, generalized helper, or extra object used to mediate between callers. Record all five in the PR description, commit body, or task report. Cite affected callers, contracts, or tests where available.

  1. Explain why the direct design fails the current requirement. Identify the concrete failure, duplicate invariant, or coupling.
  2. Explain why this boundary belongs here. Name the code and dependency it separates and the callers that benefit.
  3. Explain why the proposed API is the smallest one that works. List its operations and state what each caller uses.
  4. Explain why simpler options are insufficient. Check a local function, direct composition, explicit inputs, or an existing Moodle API as applicable.
  5. Explain why the benefit exceeds the ongoing cost. Name the observable improvement and how a test, narrower dependency, or eliminated duplication demonstrates it.

- Reject the extra abstraction if any answer depends on speculative reuse, hypothetical implementations, style alone, or replacing a short direct call with a longer call chain. Reject interfaces with only one implementation unless a verified current need satisfies all five checks.
- Use concrete classes, functions, types, and framework extensions directly when they implement a present responsibility or a required Moodle contract. Apply the five-answer gate to added indirection, including an optional layer introduced around a required Moodle class.
- Prefer composition with explicit dependencies. Remove pass-through classes, unused extension points, generic registries, and one-use forwarding methods during a scoped refactor when their callers and contracts have been checked.

## Files and directories

- Group files by responsibility and feature within Moodle's required layout. Add a directory when it names a real group of related files. Keep the plugin root for Moodle entry points and metadata required by the plugin type.
- Place autoloaded plugin types in `classes/`. Match the namespace and filename to Moodle's resolver rules. Keep one named autoloaded class, interface, trait, or enum per PHP file. Use meaningful subnamespaces for established features or responsibilities. [Moodle autoloading](https://moodledev.io/docs/5.3/apis/commonfiles)
- Place callbacks in the type-specific location supported by Moodle. Use `lib.php` for callbacks Moodle expects there. Keep callbacks short and delegate substantive behavior to the owning code. Use focused private methods or namespaced functions where their loading is explicit and appropriate. Keep related functions together when they share one narrow responsibility.
- Place installation and integration declarations in the applicable `db/` files. Place language strings in `lang/`, templates in `templates/`, JS source in `amd/src/` when needed, and tests in `tests/`. Follow Moodle's discovery rules for features such as scheduled tasks, external services, renderers, forms, and privacy providers.
- Keep small, coherent files. Split a file when it covers independent use cases or makes readers navigate unrelated responsibilities. Keep namespace, directory name, file name, and symbol focused on the same purpose. Reject catch-all directories and files named `utils`, `helpers`, `common`, or `misc` when they obscure ownership.
- Create directories and files for implemented behavior. Keep unrelated scaffolding, placeholder classes, speculative interfaces, and generated development data out of the commit.

## PHP 8.4 style and contracts

- Write for the reader who has to change the code without knowing its history. Choose names from the plugin's domain and Moodle vocabulary. Use Moodle naming conventions for symbols and preserve names mandated by Moodle and existing public contracts.
- Indent PHP with four spaces. Omit the closing PHP tag in PHP-only files. Use Moodle file headers and formatting rules for the plugin type.
- Declare parameter, return, and property types for new plugin-owned code. Use the narrowest correct native type. Use nullable types for documented absence, unions for supported alternatives, and `mixed` only at boundaries that genuinely accept unconstrained values. Reflect any framework-required signature exactly.
- Use `declare(strict_types=1)` in new plugin-owned typed implementation files. Honor the existing caller and framework contracts when modifying legacy files. Validate and normalize boundary values explicitly even when strict typing is active.
- Use explicit nullable declarations such as `?int` for nullable defaults. Declare properties and initialize them before use. Remove deprecated constructs in changed code without widening the task. Avoid PHP dynamic properties and implicit coercion of request data.
- Prefer simple expressions, early exits, and descriptive intermediate variables. Use `match`, enums, typed constants, and `readonly` where they enforce a real contract. Use PHP 8.4 features such as property hooks and asymmetric visibility only when they make a specific invariant easier to enforce and the resulting behavior remains visible at its call sites.
- Use strict comparisons for typed values. Check explicitly for sentinel values such as `false` returned by Moodle APIs. Preserve distinctions among absent values, zero, empty strings, and empty collections where the input contract makes them meaningful.
- Use PHPDoc to describe collection element types, constrained record shapes, exceptions callers handle, public contracts, and side effects that signatures cannot express. Keep types in signatures and supporting details in PHPDoc. Preserve standard tags, identifiers, license text, and upstream notices.
- Write PHP comments and PHPDoc descriptions in Russian. Use `//` for short explanations beside code and `/** ... */` for PHPDoc. Document invariants, business reasons, compatibility limits, and security decisions. Keep comments factual and update them with the code. Remove comments that merely repeat the operation.
- Store user-facing text in Moodle language packs and retrieve it with `get_string()` or the supported equivalent. Keep language strings, identifiers, and machine-readable documentation tags consistent with Moodle conventions.

## Security and privacy

- Validate the shape, type, range, and business meaning of all input at the trust boundary. Use Moodle parameter APIs with the narrowest applicable `PARAM_*` type for direct request input. Use the route, Forms API, or External Services validation contract at their respective boundaries. Validate every selected record against its expected course, activity, user, or other owning scope.
- Resolve the Moodle context for the resource and check the specific capability before protected reads, writes, downloads, exports, or queueing. Apply `require_login()` for authenticated pages and the relevant authentication mechanism for other entry points. Enforce access on the server for every entry point. Grant capabilities in the appropriate context and keep defaults as narrow as the feature permits.
- Require POST and Moodle's session-key protection for browser session actions that mutate state. Use Forms API or explicitly validate the session key according to the entry point contract. Keep GET requests read-only. Validate parameters and authorization before any side effect.
- Bind SQL values as Moodle DML parameters. Use brace-wrapped table names for custom SQL. Use Moodle's DML helpers for portable queries and explicitly allowlist any dynamic field names, sort directions, or other SQL structure. Limit result sets and use pagination for potentially large collections.
- Escape output for its actual HTML, attribute, URL, or JS context. Use escaped Mustache tags by default. Permit unescaped template output only when its input is deliberately constructed or formatted through the applicable Moodle API and its trust boundary is clear. Use `moodle_url` and Moodle rendering helpers for output they support.
- Validate uploads for size, accepted format, ownership, context, and destination. Use Moodle File API for storage and delivery. Enforce access again in the file-serving callback. Keep filesystem paths and user-controlled filenames out of direct filesystem operations.
- Validate and restrict external destinations. Use the Moodle HTTP client with its security controls and explicit timeouts. Keep TLS verification enabled. Use authorized destinations and validate redirect behavior when accepting user-controlled URLs.
- Keep credentials, session keys, private files, and personal data out of source, exceptions shown to users, logs, fixtures, and commit history. Use supported configuration for secrets. Log only the identifiers and context needed to diagnose an error. Apply Moodle Privacy API requirements when storing or processing personal data. [Moodle security policies](https://moodledev.io/general/development/policies/security)

## Persistence, errors, and background work

- Access Moodle data through the public DML API. Use delegated transactions when multiple related writes must succeed together. Keep transactions short. Reuse a Moodle lock or a database constraint when the same operation can run concurrently. Handle duplicate requests and task retries without repeating non-repeatable side effects.
- Keep HTTP requests, emails, and expensive work outside database transactions. Define what happens when such a side effect fails after a commit. Queue eligible work through Moodle's Task API and make retries safe.
- Define install-time schema changes with XMLDB. Add a matching version bump and upgrade step for changes to existing installations. Keep `db/install.xml` and the upgrade path consistent. Use the savepoint required for the plugin type. Preserve data and test upgrades from the supported previous state when touching schema or stored data.
- Handle failures where recovery, conversion, or reporting is possible. Catch specific exceptions and preserve useful context and causes. Separate user-facing messages from diagnostic details. Propagate unexpected failures to Moodle's error handling. Preserve consistent state on partial failures.
- Use Moodle scheduled or ad hoc tasks for background work. Keep task classes focused on scheduling semantics and orchestration. Bound batch sizes, handle missing records, and keep repeated executions safe. Use the local Moodle cron runner for testing. Keep environment process configuration outside the plugin.
- Use Moodle configuration APIs for plugin settings. Read settings near the boundary and pass only the values needed downstream. Validate defaults and keep existing settings compatible during upgrades.

## Refactor in verified steps

- State which behavior must stay stable. Check inputs, outputs, side effects, capability checks, transaction boundaries, compatibility, and performance assumptions. Identify what the task changes explicitly.
- Run a focused existing test before editing when practical. Add a characterization or regression test when existing coverage cannot detect a change to an important contract. Use the actual entry point or public behavior to expose the regression.
- Make the smallest coherent refactor and verify it before broadening the change. Move behavior with its tests and update every affected caller and declaration. Preserve normal entry points and existing data formats unless the task authorizes a change. Provide a migration path for supported callers and stored data when changing their contracts.
- Separate behavior-preserving restructuring from behavior changes when they can be reviewed and verified independently. Avoid broad renames, formatting churn, dependency updates, and drive-by fixes. Keep public API changes traceable to a requirement.
- Consolidate repeated business rules after confirming the callers need the same invariant. Keep unrelated cases separate even when their current implementations look alike. Delete obsolete code only after checking Moodle registration, callbacks, external consumers, and saved task or configuration references.
- Use the five-answer gate for any new abstraction introduced during a refactor. Verify that fewer modules need to know about the changed rule, or document the concrete benefit that justifies the new boundary.

## Verify and finish

- Check `git diff --check` and inspect the complete diff before committing. Keep unrelated files, secrets, database dumps, cache directories, and local configuration out of the commit.
- Run `php -l` with PHP 8.4 on changed PHP files. Run the repository's configured Moodle code-style and static-analysis checks where present. Use the configured CI commands and rules when they exist. Document missing tools and keep suppressions narrow and justified.
- Run focused Moodle PHPUnit tests for changed logic and Moodle integrations. Initialize the test environment from the Moodle checkout when needed. Use Moodle test base classes and generators where database state, users, courses, contexts, or capabilities are involved. Cover relevant rejection cases and permission boundaries. Cover retries and rollback when the behavior can fail midway.
- Run a representative web, CLI, or task check through the real entry point when the change affects that workflow. Test fresh installation and upgrade when changing schema or installation behavior. Confirm test execution and exit status, and report passed, failed, skipped, and unrun checks accurately.
- Confirm that every changed function has one named responsibility, every public symbol has a caller or framework contract, every added layer has five recorded reasons, and every new trust boundary enforces input, context, and output requirements.
- Summarize the behavior, compatibility impact, checks run, and remaining failures in the handoff. Identify baseline failures separately from failures introduced by the change. Keep assertions, error reporting, and validation active.
