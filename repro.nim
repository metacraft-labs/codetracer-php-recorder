import repro_project_dsl
import repro_dsl_stdlib/foreign_env

package projectEnvironment:
  uses:
    # Workspace sibling, cloned beside this repository: the extension links
    # its trace-writer shared library and the tests decode recordings with its
    # ct-print (ext/build.sh, flake.nix's shellHook, .github/sibling-repos).
    # Naming it here is what puts its pinned revision in this repo's
    # repro.lock, which CI's setup-dev-env clones it at.
    "codetracer-trace-format-nim"

  devEnv:
    useFlakeDevShell()
