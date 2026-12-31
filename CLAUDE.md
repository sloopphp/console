# sloopphp/console

Runs commands of a command line tool. `Console` is the entry point; `Command`, `Argument`, `Option`, `Project` and `CommandResult` are the rest of the public API, with the commands that `composer.json` registers for `jib`. Classes marked `@internal` may change at any time.

## Rules

- With `--json`, STDOUT has one JSON document and nothing else, also when something goes wrong. The README lists what is up to the application and the command. New output goes through `Reporter`. Code of others runs inside `Runner::aside()`, except `run()` of the command.
- The command line is checked before the application is created, and a command without constructor parameters never creates it.
- A broken command does not stop the others: read its class only when it runs or is listed.
- Never print the values of the arguments of a stack trace. They can be secrets. The README says when PHP can still do it.
- No dependency on sloopphp/framework, so that the framework can require this package. It is in `require-dev` only, to check what `make:*` creates.
- Exit codes are 0, 1, 2 and 141, as in the README. Scripts depend on them.

## Working here

- Run `.claude/quality-gate.sh` before committing, with `--with-mutation` when `src/` changed.
- The classes in `tests/Fixtures/app/src/` are what `make:*` creates, byte for byte. When a command changes, change them too: PHPStan and the code style check them there.
- Infection cannot put a mutant into the processes that `ConsoleTest` starts. Lines that only run there need a test in the same process too, such as `ConsoleInProcessTest`.
- Every class, method and property in `src/` has a PHPDoc with a description, `@param`, `@return` and `@throws`.
  Tests have none, except types PHPStan needs.
- Test methods are named `test` + a sentence in camelCase. No `#[Test]`.
- No `ignoreErrors` or baseline in `phpstan.neon`, no entry in `infection.json5` for a mutant a test could kill.
- Commit messages start with `feat`, `fix`, `docs`, `refactor`, `test`, `chore`, `style` or `ci`.
- Work on a branch and open a pull request; `main` is protected.
