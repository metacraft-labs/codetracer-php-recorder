## repro.nim — the CodeTracer revision this recorder's downstream lane tests
## against.
##
## This is a project of its own, nested in codetracer-php-recorder, with its
## own `repro.lock`. It pins exactly one repository, `codetracer`, and nothing
## is built from it. The recorder's own `repro.nim` (at the repository root)
## names what the recorder is BUILT from; codetracer is not one of those, so
## declaring it there would put it in the recorder's develop set and in every
## refresh of its lock. Here it is a test pin, refreshed by hand.
##
## Consumer: `.github/workflows/cross-repo-tests.yml`. Its first job reads the
## `codetracer` revision from `ci/downstream/repro.lock` (or takes a 40-hex
## `codetracer_revision` from a manual dispatch) and hands it to codetracer's
## reusable `php-recorder-downstream.yml`, which clones codetracer at that
## commit beside this checkout and runs CodeTracer's PHP consumers against a
## recording made with THIS revision's extension. Every other sibling that run
## needs comes from codetracer's own locks at that commit. A branch tip is
## never used. `tests/test_downstream_lane.sh` holds the lock and the workflow
## to that.
##
## To move the pin: check codetracer out beside this repository at the new
## revision (a PUBLISHED commit: CI clones it), run `repro lock refresh .` in
## this directory, and commit the lock. The revision must carry codetracer's
## `ci/test/php-recorder-consumers.sh`; the reusable workflow refuses one that
## does not.
import repro_project_dsl

package codetracer_php_recorder_downstream:
  defaultToolProvisioning "path"
  uses:
    "codetracer"
  build:
    # Nothing is built here: codetracer is consumed as source by the
    # downstream lane. A package with no `build:` block is not solved, so the
    # lock would record nothing.
    discard
