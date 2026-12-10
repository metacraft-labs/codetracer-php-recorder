{
  description = "Development environment for codetracer-php-recorder";

  inputs = {
    nixpkgs.url = "github:NixOS/nixpkgs/nixos-25.11";
    pre-commit-hooks.url = "github:cachix/git-hooks.nix";

    # Sibling repo source — the PHP extension links against the Nim trace
    # writer FFI shared library produced from codetracer-trace-format-nim
    # (NOT the Rust FFI in codetracer-trace-format). Only the Nim writer
    # produces the canonical V4 multi-stream CTFS layout that ct-print can
    # decode — see ext/build.sh for the rationale. We don't fetch the binary
    # here (the dev shell builds it from the sibling checkout); this input
    # only exists so `nix flake check` can resolve the source for
    # derivations that need it.
    codetracer-trace-format-nim = {
      url = "github:metacraft-labs/codetracer-trace-format-nim/dev";
      flake = false;
    };
  };

  outputs =
    {
      self,
      nixpkgs,
      pre-commit-hooks,
      codetracer-trace-format-nim,
    }:
    let
      systems = [
        "x86_64-linux"
        "aarch64-linux"
        "x86_64-darwin"
        "aarch64-darwin"
      ];
      forEachSystem = nixpkgs.lib.genAttrs systems;
    in
    {
      checks = forEachSystem (system: {
        pre-commit-check = pre-commit-hooks.lib.${system}.run {
          src = ./.;
          hooks = {
            lint = {
              enable = true;
              name = "Lint";
              entry = "just lint";
              language = "system";
              pass_filenames = false;
            };
          };
        };
      });

      devShells = forEachSystem (
        system:
        let
          pkgs = import nixpkgs { inherit system; };
          preCommit = self.checks.${system}.pre-commit-check;
          # PHP with development headers and the FFI extension enabled.
          # `dev` output exposes phpize / php-config / php source headers
          # needed to build the codetracer.so PECL-style C extension.
          # FFI is required so the source-level preprocessor fallback can
          # call into libcodetracer_trace_writer_ffi.so at runtime.
          phpWithDev = pkgs.php.withExtensions (
            { enabled, all }:
            enabled
            ++ [
              all.ffi
              all.opcache
            ]
          );
          # The committed `.pre-commit-config.yaml` is what the pre-commit hook
          # runs, with the flake's pre-commit: the flake provides the tools, the
          # committed config provides the rules. git-hooks.nix's own installer
          # refuses to replace a committed config and then installs nothing.
          installGitHooks = ''
            bash ${./scripts/install-git-hooks.sh} ${pkgs.lib.getExe preCommit.config.package} || exit $?
          '';
          # The hooks are installed into
          # `git rev-parse --show-toplevel` of the directory the shell is entered
          # from, so `nix develop /path/to/this-repo` run inside another checkout
          # would plant this repository's hooks there. `ownRepoOnly` runs a snippet
          # only when that toplevel is this repository, recognised by a `flake.nix`
          # identical to the one this shell was evaluated from; anything it cannot
          # establish counts as another repository, so it fails safe.
          # tests/test_dev_shell_writes_nothing_elsewhere.sh
          ownRepoOnly = script: ''
            _own_repo_root="$(${pkgs.git}/bin/git rev-parse --show-toplevel 2>/dev/null || true)"
            if [ -n "$_own_repo_root" ] && [ -f "$_own_repo_root/flake.nix" ] \
              && [ "$(${pkgs.coreutils}/bin/sha256sum "$_own_repo_root/flake.nix" | ${pkgs.coreutils}/bin/cut -d' ' -f1)" \
                = "${builtins.hashFile "sha256" ./flake.nix}" ]; then
            ${script}
            # A clone where git-hooks.nix's own installer once ran keeps its RELATIVE
            # core.hooksPath `.git/hooks`, in the config every worktree shares. A linked
            # worktree cannot resolve it (there `.git` is a file), so git silently runs
            # no hooks there. Point it at the common hooks directory instead.
            if [ "$(${pkgs.git}/bin/git config --local --get core.hooksPath 2>/dev/null)" = .git/hooks ]; then
              ${pkgs.git}/bin/git config --local core.hooksPath "$(${pkgs.git}/bin/git rev-parse --path-format=absolute --git-common-dir)/hooks"
            fi
            # `pre-commit install` (and git-hooks.nix's installer, where it once ran)
            # moves each Reprobuild hook dispatcher aside to `<hook>.legacy` and puts
            # its shim in the slot, so the managed hook (for pre-push, the publication
            # gate) runs only by accident. Put the dispatcher back and chain the shim as
            # `<hook>.repro-local`, which the dispatcher runs: the layout
            # `repro hooks ensure --vcs` produces.
            _hooks="$(${pkgs.git}/bin/git rev-parse --path-format=absolute --git-path hooks 2>/dev/null || true)"
            for _legacy in "$_hooks"/*.legacy; do
              [ -f "$_legacy" ] && grep -q 'reprobuild hook dispatcher' "$_legacy" || continue
              _slot="''${_legacy%.legacy}"
              if [ -f "$_slot" ] && grep -q 'reprobuild hook dispatcher' "$_slot"; then
                rm -f "$_legacy"
              elif [ ! -e "$_slot" ] || grep -Eq '^# File generated by (pre-commit|prek)' "$_slot"; then
                if [ -f "$_slot.repro-local" ] && ! grep -Eq '^# File generated by (pre-commit|prek)' "$_slot.repro-local"; then
                  echo "git-hooks: $_slot.repro-local is your own hook; run 'repro hooks ensure --vcs' to reconcile." >&2
                  continue
                fi
                if [ -e "$_slot" ]; then mv -f "$_slot" "$_slot.repro-local"; fi
                mv -f "$_legacy" "$_slot"
              else
                echo "git-hooks: $_slot is not a pre-commit shim; run 'repro hooks ensure --vcs' to reconcile." >&2
              fi
            done
            unset _hooks _legacy _slot
            fi
            unset _own_repo_root
          '';
        in
        {
          default = pkgs.mkShell {
            packages = with pkgs; [
              # PHP itself (with dev headers + FFI extension enabled).
              # phpize, php-config, and the PHP source headers come from
              # the .unwrapped.dev output of the underlying php derivation.
              phpWithDev
              phpWithDev.unwrapped.dev
              # `composer validate`, which `just verify-package composer`
              # runs on composer.json (Repo-Requirements §2.5.3).
              phpWithDev.packages.composer

              # Nim toolchain for building the sibling
              # codetracer-trace-format-nim artifacts the tests need:
              # libcodetracer_trace_writer.so (`nimble buildSharedLib`) and
              # ct-print (`nimble buildCtPrint`).  nimble fetches the
              # writer's `stew` / `results` dependencies and runs those tasks,
              # so the flags stay the ones the writer repo defines.
              nim
              nimble

              # Build automation
              just
              prek
              gnumake
              autoconf
              automake
              libtool
              pkg-config

              # Trace format dependencies — zstd is needed by the Nim FFI
              # at link time (CTFS uses seekable-zstd compression).
              zstd
            ];

            # repro.nim's typed builds of the trace writer and ct-print link
            # this zstd; it reads the two paths when it plans (the names are
            # the ones codetracer-trace-format-nim's own dev shell exports).
            CT_ZSTD_INCLUDE_DIR = "${pkgs.zstd.dev}/include";
            CT_ZSTD_LIB_DIR = "${pkgs.zstd.out}/lib";

            # The PHP extension's build.sh expects to find the prebuilt
            # FFI library in a sibling checkout of codetracer-trace-format-nim.
            # Override with TRACE_FORMAT_NIM_DIR when working off a different
            # path.
            shellHook = ''
              ${ownRepoOnly installGitHooks}
              if [ -z "''${TRACE_FORMAT_NIM_DIR:-}" ] && [ -d "$PWD/../codetracer-trace-format-nim" ]; then
                export TRACE_FORMAT_NIM_DIR="$PWD/../codetracer-trace-format-nim"
              fi
              # repro.nim's typed compile of the extension passes these to gcc,
              # as the phpize'd configure does: this PHP's include directories.
              CT_PHP_INCLUDES="$(php-config --includes)"
              export CT_PHP_INCLUDES
            '';
          };
        }
      );
    };
}
