#!/bin/bash
# Run a PHP script with CodeTracer tracing enabled.
# Usage: ./scripts/run_with_tracing.sh script.php [args...]
#
# The extension links the Nim writer (ext/build.sh), so this script puts that
# library on the loader path.  If the library or the extension does not load,
# the script exits with an error instead of running the program unrecorded.

set -euo pipefail

SCRIPT_DIR="$(cd "$(dirname "$0")/.." && pwd)"
EXT_PATH="$SCRIPT_DIR/ext/modules/codetracer.so"
TRACE_FORMAT_NIM_DIR="${TRACE_FORMAT_NIM_DIR:-$SCRIPT_DIR/../codetracer-trace-format-nim}"
FFI_LIB="$TRACE_FORMAT_NIM_DIR/libcodetracer_trace_writer.so"

if [ ! -f "$EXT_PATH" ]; then
    echo "Error: extension not built. Run: cd ext && bash build.sh" >&2
    exit 1
fi

if [ ! -f "$FFI_LIB" ]; then
    echo "Error: Nim trace writer library not found at $FFI_LIB" >&2
    echo "Build it with: cd $TRACE_FORMAT_NIM_DIR && nimble buildSharedLib" >&2
    exit 1
fi

export CODETRACER_ENABLED=1
export CODETRACER_OUTPUT_DIR="${CODETRACER_OUTPUT_DIR:-/tmp/codetracer_traces}"
export LD_LIBRARY_PATH="$TRACE_FORMAT_NIM_DIR${LD_LIBRARY_PATH:+:$LD_LIBRARY_PATH}"

mkdir -p "$CODETRACER_OUTPUT_DIR"

if ! CODETRACER_ENABLED=0 php -d "extension=$EXT_PATH" -r 'exit(extension_loaded("codetracer") ? 0 : 1);'; then
    echo "Error: the codetracer extension failed to load" >&2
    exit 1
fi

exec php -d "extension=$EXT_PATH" "$@"
