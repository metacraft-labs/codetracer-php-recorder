## The CodeTracer PHP recorder's build graph.
##
## `repro build` (the `default` collection) ships what `just build` ships:
## ext/modules/codetracer.so, the PHP extension, linked against the Nim trace
## writer's shared library. `repro test` (the `test` collection) runs every
## test file `just test` runs, each in its own php action with the
## environment the Justfile gives it, unfiltered and without new skips.
## tests/test_repro_graph.sh holds the two runners to that.
##
## Every edge is a typed tool call; nothing runs ext/build.sh, just or nimble:
##   * the writer library the extension links and the ct-print decoder the
##     tests read recordings with come from codetracer-trace-format-nim's own
##     constructors (build_writer_artifacts), so their compiler flags live in
##     that repository;
##   * `phpize` and `configure` prepare ext/ as ext/build.sh does;
##   * gcc compiles ext/codetracer_php.c and links the extension with the
##     include directories, defines and link flags of the make build that
##     those two prepare;
##   * php runs each test file.
##
## Run it in the dev shell (`nix develop`): path provisioning takes the tools
## from its PATH, and the recipe reads the PHP and zstd locations the shell
## exports (CT_PHP_INCLUDES, CT_ZSTD_INCLUDE_DIR, CT_ZSTD_LIB_DIR), refusing
## to plan without them.
import std/[os, strutils]
import repro_project_dsl
import repro_dsl_stdlib/foreign_env
import "../codetracer-trace-format-nim/build_writer_artifacts"

const
  nimRoot = "../codetracer-trace-format-nim"
    ## The workspace sibling that owns the trace writer and ct-print.
  extension = "ext/modules/codetracer.so"
    ## The shipping artifact, where `just build` leaves it.
  testPool = "codetracer-php-recorder.tests"
    ## `just test` runs its test files one after another; so does this graph.
  justTestFiles = [
    # (file, loads the extension, environment of its `just test` line)
    ("tests/test_extension.php", true, "extension"),
    ("tests/test_e2e.php", false, "writer"),
    ("tests/test_recorder_semantics.php", false, "writer"),
    ("tests/test_instrumenter.php", false, ""),
    ("tests/test_e2e_preprocessor.php", false, ""),
    ("tests/test_request_spans.php", true, "writer"),
  ]

proc declaredEnv(name: string): string =
  ## A location the dev shell exports. Reading it makes it an input of the
  ## graph, so a different shell plans again.
  providerEnvironmentInput(name)
  result = getEnv(name)
  doAssert result.len > 0,
    name & " is not set: run repro from this repository's dev shell " &
    "(`nix develop`), which exports it"

proc typedCall(tool, id: string; args: seq[string]): PublicCliCall =
  publicCliCall(tool, tool, "", id & ".invoke", @[
    cliArgSeq("args", args, kind = cpkPositional)])

package codetracer_php_recorder:
  defaultToolProvisioning "path"

  uses:
    # PHP: the interpreter (whose directory also holds php-fpm, which
    # tests/test_request_spans.php starts) and the extension build tools.
    "php"
    "php-config"
    "phpize"
    # phpize runs autoconf and autoheader; configure is a POSIX shell script.
    "autoconf"
    "m4"
    "sh"
    "sed"
    "grep"
    "awk"
    "cat"
    "cp"
    "mv"
    "rm"
    "mkdir"
    "chmod"
    "ln"
    "tr"
    "sort"
    "head"
    "uname"
    "diff"
    # The C compiler: the extension's compile and link, and the back end
    # `nim c` uses for the writer library and ct-print.
    "gcc >=12"
    "nim >=2.2 <3.0"

  # Workspace siblings, cloned beside this repository at the revisions
  # repro.lock pins: this recipe imports codetracer-trace-format-nim's
  # build_writer_artifacts and builds its writer library and ct-print from
  # that checkout, compiling them against nim-stew and nim-results (its
  # nimble `requires`). They are pinned rather than `uses:` entries, which
  # would also compile each sibling's own recipe into this one, and
  # codetracer-trace-format-nim's recipe plans only inside that repository's
  # dev shell.
  pinned:
    "codetracer-trace-format-nim"
    "nim-stew"
    "nim-results"

  devEnv:
    useFlakeDevShell()

  build:
    # Reprobuild runs every `build:` body once more while the provider starts,
    # with no request and so no project root. The graph below needs absolute
    # paths under the project root, so only a real invocation builds it.
    if not providerStartupBodyActive():
      let root = activeProviderProjectRoot()
      let nimDir = normalizedPath(root / nimRoot)
      let extDir = root / "ext"
      let zstdIncludeDir = declaredEnv("CT_ZSTD_INCLUDE_DIR")
      let zstdLibDir = declaredEnv("CT_ZSTD_LIB_DIR")
      let phpIncludes = declaredEnv("CT_PHP_INCLUDES").splitWhitespace()
      var nimDependencyDirs: seq[string] = @[]
      for dependencyRoot in ["../nim-stew", "../nim-results"]:
        nimDependencyDirs.add(normalizedPath(root / dependencyRoot))

      # ---- The trace writer the extension links (`nimble buildSharedLib`).
      let writer = buildSharedLib(nimRoot, nativeIncludeDir = zstdIncludeDir,
        nativeLibDir = zstdLibDir, nimDependencyDirs = nimDependencyDirs)
      let writerLibrary = normalizedPath(root / sharedLibraryPath(nimRoot))

      # ---- ext/build.sh: phpize, then configure with the writer's flags.
      # Both run in ext/, so every path they declare is absolute. phpize
      # copies its build files out of the PHP installation read-only, which
      # is why build.sh makes them writable before it runs again; removing
      # them before the run has the same effect.
      let phpizeOutputs = @[extDir / "build", extDir / "run-tests.php",
        extDir / "configure.ac", extDir / "configure", extDir / "config.h.in"]
      let phpize = buildAction("codetracer-php-recorder.phpize",
        typedCall("phpize", "codetracer-php-recorder.phpize", @[]),
        inputs = @[extDir / "config.m4"], outputs = phpizeOutputs,
        declaredOutputs = phpizeOutputs, removeBeforeRun = phpizeOutputs,
        scratchDirs = @[extDir / "autom4te.cache"],
        toolIdentityRefs = @["phpize", "autoconf", "m4", "sh", "sed", "grep",
          "cat", "cp", "rm", "mkdir", "chmod"],
        dependencyPolicy = automaticMonitorPolicy(),
        cwdKind = acwdCustom, cwdCustomPath = extDir)

      # configure also rewrites one of phpize's outputs in place (it comments
      # the PACKAGE_* macros out of config.h.in), so the next build finds that
      # output changed and runs this chain again, as ext/build.sh does on
      # every build. The writer and ct-print edges stay cached.
      let configureOutputs = @[extDir / "config.h", extDir / "config.status",
        extDir / "config.log", extDir / "config.nice", extDir / "libtool",
        extDir / "Makefile", extDir / "Makefile.fragments",
        extDir / "Makefile.objects"]
      let configure = buildAction("codetracer-php-recorder.configure",
        typedCall("sh", "codetracer-php-recorder.configure", @["./configure",
          "--enable-codetracer",
          "CFLAGS=-I" & nimDir / "include",
          "LDFLAGS=-L" & nimDir &
            " -lcodetracer_trace_writer -lzstd -lm -ldl -lpthread"]),
        deps = combineActionDeps([], [phpize, writer]),
        inputs = phpizeOutputs & @[extDir / "config.m4", writerLibrary],
        outputs = configureOutputs, declaredOutputs = configureOutputs,
        removeBeforeRun = configureOutputs,
        # build.sh exports it so that configure's "can a compiled program
        # run" check finds the writer library.
        env = @[("LD_LIBRARY_PATH", nimDir)],
        toolIdentityRefs = @["sh", "gcc", "php-config", "sed", "grep", "awk",
          "cat", "cp", "mv", "rm", "mkdir", "chmod", "ln", "tr", "sort",
          "head", "uname", "diff"],
        dependencyPolicy = automaticMonitorPolicy(),
        cwdKind = acwdCustom, cwdCustomPath = extDir)

      # ---- make: the gcc lines libtool runs for the Makefile above. Only
      # make's dependency-file flags (-MMD -MF -MT) are left out: the engine
      # records the headers the compile reads itself.
      let objectFile = root / ".repro/build/php-extension/codetracer_php.o"
      let compile = buildAction("codetracer-php-recorder.compile",
        typedCall("gcc", "codetracer-php-recorder.compile",
          @["-I.", "-I" & extDir] & phpIncludes &
          @["-DHAVE_CONFIG_H", "-I" & nimDir / "include", "-D_GNU_SOURCE",
            "-DZEND_COMPILE_DL_EXT=1", "-c", extDir / "codetracer_php.c",
            "-fPIC", "-DPIC", "-o", objectFile]),
        deps = combineActionDeps([], [configure]),
        inputs = @[extDir / "codetracer_php.c", extDir / "php_codetracer.h",
          extDir / "codetracer_trace_writer.h", extDir / "config.h"],
        outputs = @[objectFile], declaredOutputs = @[objectFile],
        toolIdentityRefs = @["gcc"],
        dependencyPolicy = automaticMonitorPolicy(),
        cwdKind = acwdCustom, cwdCustomPath = extDir)

      let link = buildAction("codetracer-php-recorder.link",
        typedCall("gcc", "codetracer-php-recorder.link",
          @["-shared", objectFile, "-L" & nimDir,
            "-lcodetracer_trace_writer", "-lzstd", "-lm", "-ldl", "-lpthread",
            "-Wl,-soname", "-Wl,codetracer.so", "-o", root / extension]),
        deps = combineActionDeps([], [compile, writer]),
        inputs = @[objectFile, writerLibrary],
        outputs = @[root / extension], declaredOutputs = @[root / extension],
        toolIdentityRefs = @["gcc"],
        dependencyPolicy = automaticMonitorPolicy(),
        cwdKind = acwdCustom, cwdCustomPath = extDir)
      discard collect("default", @[link])

      # ---- `just test`: one php action per test file, one at a time.
      let decoder = buildCtPrint(nimRoot, nativeIncludeDir = zstdIncludeDir,
        nativeLibDir = zstdLibDir, nimDependencyDirs = nimDependencyDirs)
      discard buildPool(testPool, 1'u32)
      var tests: seq[BuildActionDef] = @[]
      for (file, loadsExtension, environment) in justTestFiles:
        let stem = file.extractFilename.changeFileExt("")
        let id = "codetracer-php-recorder.test." & stem
        let tmp = root / ".repro/build/php-test-tmp" / stem
        var args: seq[string] = @[]
        if loadsExtension:
          args.add(@["-d", "extension=" & extension])
        args.add(file)
        # The tests find the writer and ct-print through TRACE_FORMAT_NIM_DIR,
        # as the dev shell sets it for `just test`; their temporary files go
        # to a directory of their own, emptied before each run.
        var env = @[("TRACE_FORMAT_NIM_DIR", nimDir),
          ("TMPDIR", tmp)]
        if environment == "extension":
          env.add(@[("CODETRACER_ENABLED", "1"),
            ("CODETRACER_OUTPUT_DIR", "/tmp/codetracer_test_traces")])
        if environment in ["extension", "writer"]:
          env.add(("LD_LIBRARY_PATH", nimDir))
        tests.add(buildAction(id, typedCall("php", id, args),
          deps = combineActionDeps([], [link, writer, decoder]),
          inputs = @[root / file, root / "tests/lib", root / "tests/programs",
            root / "src", root / extension, writerLibrary,
            normalizedPath(root / ctPrintPath(nimRoot))],
          env = env, scratchDirs = @[tmp], pool = testPool,
          toolIdentityRefs = @["php", "php-config", "gcc", "rm"],
          dependencyPolicy = automaticMonitorPolicy(), cacheable = false))
      discard collect("test", tests)
