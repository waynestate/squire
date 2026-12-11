#!/usr/bin/env bash
# oracle-image-publish.sh: builds Squire's Oracle-ready images and publishes them.
#
# For GitLab CI only (a Linux runner without a Docker daemon): it drives buildah
# with --storage-driver=vfs --isolation=chroot, builds the platforms it is given
# (linux/amd64 and linux/arm64 unless --platforms says otherwise) from the same
# Dockerfiles and build args that scripts/oracle-image-build.sh uses, assembles a
# manifest list, and pushes it to the group's images project as
# <registry image>-oracle-<flavour>:<php>-<tag> (immutable) and
# <registry image>-oracle-<flavour>:<php> (floating). Usage:
#
#   scripts/oracle-image-publish.sh --flavour sail|parity --php 8.4 \
#       --tag 0.4.1 --registry-image <path> [--platforms arm64|amd64|amd64,arm64] \
#       [--stage|--assemble] [--dry-run]
#
# The default mode builds the given platforms and pushes the list. --stage builds
# exactly one platform, natively (the runner's own architecture), and pushes it as
# the single-arch tag <php>-<tag>-<arch>; --assemble builds nothing: it stitches
# the staged single-arch tags into the one manifest list per image and pushes the
# list. The CI jobs use the two modes: oracle-images stages the linux/arm64 half
# on the default runner, oracle-images-amd64 stages the linux/amd64 half natively
# on a runner tagged amd64, and oracle-images-manifest assembles the staged halves
# into the list (see .gitlab-ci.yml and MAINTAINING.md, Publishing the Oracle
# images).
#
# In CI, --registry-image is the images project path inside the destination
# registry; before pushing, the script logs in to that registry's host with
# the registry user and token variables from the CI job (the token over stdin, never
# on the command line).
# --dry-run builds everything and prints what would be pushed, without logging
# in or pushing anything, so it needs no registry variables.

set -euo pipefail

flavour=""
php_line="8.4"
tag=""
registry_image=""
platforms="amd64,arm64"
dry_run=0
stage=0
assemble=0

usage() {
    printf 'usage: %s --flavour sail|parity --php 8.3|8.4|8.5 --tag <squire tag> --registry-image <path> [--platforms amd64,arm64] [--stage|--assemble] [--dry-run]\n' "$0" >&2
}

while [ $# -gt 0 ]; do
    case "$1" in
    --flavour)
        flavour="${2:?--flavour needs a value}"
        shift 2
        ;;
    --php)
        php_line="${2:?--php needs a value}"
        shift 2
        ;;
    --tag)
        tag="${2:?--tag needs a value}"
        shift 2
        ;;
    --registry-image)
        registry_image="${2:?--registry-image needs a value}"
        shift 2
        ;;
    --platforms)
        platforms="${2:?--platforms needs a value}"
        shift 2
        ;;
    --stage)
        if [ "$assemble" -eq 1 ]; then
            echo "oracle-image-publish: --stage and --assemble are mutually exclusive" >&2
            usage
            exit 1
        fi
        stage=1
        shift
        ;;
    --assemble)
        if [ "$stage" -eq 1 ]; then
            echo "oracle-image-publish: --stage and --assemble are mutually exclusive" >&2
            usage
            exit 1
        fi
        assemble=1
        shift
        ;;
    --dry-run)
        dry_run=1
        shift
        ;;
    -h | --help)
        usage
        exit 0
        ;;
    *)
        echo "oracle-image-publish: unknown argument: $1" >&2
        usage
        exit 2
        ;;
    esac
done

case "$flavour" in
sail | parity) ;;
*)
    echo "oracle-image-publish: --flavour must be sail or parity" >&2
    exit 2
    ;;
esac

case "$php_line" in
8.3 | 8.4 | 8.5) ;;
*)
    echo "oracle-image-publish: --php must be 8.3, 8.4 or 8.5" >&2
    exit 2
    ;;
esac

# The platforms to build: amd64, arm64 or both, comma separated, each once.
want_amd64=0
want_arm64=0
IFS=',' read -r -a platform_list <<<"$platforms"
for p in "${platform_list[@]}"; do
    case "$p" in
    amd64) want_amd64=1 ;;
    arm64) want_arm64=1 ;;
    *)
        echo "oracle-image-publish: --platforms takes amd64, arm64 or amd64,arm64 (got '${platforms}')" >&2
        exit 2
        ;;
    esac
done
if [ "$want_amd64" -eq 0 ] && [ "$want_arm64" -eq 0 ]; then
    echo "oracle-image-publish: --platforms takes amd64, arm64 or amd64,arm64 (got '${platforms}')" >&2
    exit 2
fi
if [ "$stage" -eq 1 ] && [ "$want_amd64" -eq 1 ] && [ "$want_arm64" -eq 1 ]; then
    echo "oracle-image-publish: --stage builds exactly one platform: pass --platforms amd64 or --platforms arm64 (got '${platforms}')" >&2
    usage
    exit 2
fi
if [ "$assemble" -eq 1 ] && [ "$dry_run" -eq 1 ]; then
    echo "oracle-image-publish: --assemble needs the staged images, so it cannot dry-run" >&2
    usage
    exit 2
fi

if [ -z "$registry_image" ]; then
    echo "oracle-image-publish: --registry-image is required" >&2
    exit 2
fi

if [ -z "$tag" ] && { [ "$assemble" -eq 1 ] || [ "$dry_run" -eq 0 ]; }; then
    echo "oracle-image-publish: --tag is required (unless --dry-run)" >&2
    exit 2
fi

command -v buildah >/dev/null 2>&1 || {
    echo "oracle-image-publish: buildah is not on PATH" >&2
    exit 1
}

repo_root="$(cd "$(dirname "$0")/.." && pwd)"

# The pinned base for this PHP line: one row per line in images/oracle/php-images.txt.
php_image="$(awk -v line="$php_line" '$1 == line { print $2 }' "$repo_root/images/oracle/php-images.txt")"
if [ -z "$php_image" ]; then
    echo "no pinned base for PHP ${php_line} in images/oracle/php-images.txt; add a row (see MAINTAINING.md)" >&2
    exit 2
fi
workdir="$(mktemp -d)"

cleanup() {
    rm -rf "$workdir"
}
trap cleanup EXIT

# The CI runner has no overlay support under its container runtime, so every
# buildah call uses the vfs storage driver and chroot isolation (no namespaces,
# no Docker daemon, no qemu for the native platform).
STORAGE=(--storage-driver=vfs)

bud() {
    buildah "${STORAGE[@]}" bud --isolation=chroot "$@"
}

# The registry login, shared by every mode that pushes: the token goes over
# stdin, never on the command line. It sets authfile and push_args for the
# push commands that follow.
login_to_registry() {
    if [ -z "${NOUGAT_REGISTRY_USER:-}" ] || [ -z "${NOUGAT_REGISTRY_TOKEN:-}" ]; then
        echo "oracle-image-publish: NOUGAT_REGISTRY_USER and NOUGAT_REGISTRY_TOKEN must be set to push" >&2
        exit 1
    fi
    registry_host="${registry_image%%/*}"
    authfile="$workdir/auth.json"
    echo "[squire] ==> logging in to ${registry_host}"
    printf '%s\n' "$NOUGAT_REGISTRY_TOKEN" | buildah login --authfile "$authfile" -u "$NOUGAT_REGISTRY_USER" --password-stdin "$registry_host"
    push_args=(--authfile "$authfile")
}

# The runner's own architecture, for the native-only check of --stage.
case "$(uname -m)" in
x86_64 | amd64) native=amd64 ;;
aarch64 | arm64) native=arm64 ;;
*) native="" ;;
esac

if [ "$stage" -eq 1 ]; then
    # --stage builds exactly one platform (validated above), and only on a
    # runner whose own architecture is that platform.
    if [ "$want_amd64" -eq 1 ]; then
        stage_arch=amd64
    else
        stage_arch=arm64
    fi
    if [ "$stage_arch" != "$native" ]; then
        echo "oracle-image-publish: --stage builds natively only: this runner is linux/${native}, asked for linux/${stage_arch}. In CI the amd64 half runs on a runner tagged amd64." >&2
        exit 1
    fi
    build_order=("$stage_arch")
elif [ "$assemble" -eq 1 ]; then
    # Assemble mode stitches the staged halves into the list, in the order
    # amd64, arm64.
    build_order=()
    if [ "$want_amd64" -eq 1 ]; then
        build_order+=(amd64)
    fi
    if [ "$want_arm64" -eq 1 ]; then
        build_order+=(arm64)
    fi
else
    # The runner's own architecture builds without emulation, so it goes first: a
    # runner that cannot run the other one still proves its own half before the
    # script stops.
    if [ "$native" = arm64 ]; then
        candidates=(arm64 amd64)
    else
        candidates=(amd64 arm64)
    fi
    build_order=()
    for arch in "${candidates[@]}"; do
        if { [ "$arch" = amd64 ] && [ "$want_amd64" -eq 1 ]; } || { [ "$arch" = arm64 ] && [ "$want_arm64" -eq 1 ]; }; then
            build_order+=("$arch")
        fi
    done
fi
echo "[squire] ==> platforms: $(printf 'linux/%s ' "${build_order[@]}")"

# Only apt and network flakes, never a real compile or checksum error: install-oracle.sh's "SHA-256 mismatch" must not retry, and it matches none of these.
TRANSIENT_BUILD_ERRORS='Mirror sync in progress|Hash Sum mismatch|Some index files failed to download|Failed to fetch|Temporary failure resolving|Could not resolve|Connection timed out|Connection reset|Unable to connect|dpkg: error processing archive|Unable to correct|503 Service|502 Bad Gateway'

# Stamp each line of a build's combined output with whole seconds since the
# attempt started and append it to the log; echo to the job log only the lines
# that mark progress (STEP, COMMIT, Successfully) or mention an error. It
# always returns 0, so under pipefail the pipeline's status is the build's.
oracle_stamp() {
    local log="$1" start="$2"
    local line lower elapsed show
    while IFS= read -r line || [ -n "$line" ]; do
        elapsed=$((SECONDS - start))
        printf '[%ss] %s\n' "$elapsed" "$line" >>"$log"
        lower="${line,,}"
        show=0
        case "$line" in
        'STEP '* | 'COMMIT '* | 'Successfully '*)
            show=1
            ;;
        esac
        case "$lower" in
        *error* | *e:*)
            show=1
            ;;
        esac
        if [ "$show" -eq 1 ]; then
            printf '[%ss] %s\n' "$elapsed" "$line"
        fi
    done
    return 0
}

# Run one build, keeping its log for diagnosis. A build for an architecture the
# runner cannot run dies at its first RUN step with "exec format error" (buildah
# prints it in lower case); say so plainly. The job cannot fix that itself: it
# is not privileged, so it cannot register qemu binfmt handlers, and only the
# runner host can. A build that dies of a transient apt or mirror flake is
# retried once or twice, bounded by the number of attempts and by the script's
# own age, so a job that is already late fails instead of sleeping past its
# limit.
run_bud() {
    local log="$1" arch="$2"
    shift 2
    local attempt=1 start transient_line
    while :; do
        start=$SECONDS
        : >"$log"
        if ! bud "$@" 2>&1 | oracle_stamp "$log" "$start"; then
            if grep -qi "exec format error" "$log"; then
                echo "oracle-image-publish: the linux/${arch} build failed: this ${native:-$(uname -m)} runner cannot run linux/${arch} binaries (no qemu binfmt emulation on its host). In CI each half builds natively: linux/amd64 on a runner tagged amd64, linux/arm64 on the default runner. Check which runner this job ran on." >&2
                exit 1
            fi
            transient_line="$(grep -im1 -E "$TRANSIENT_BUILD_ERRORS" "$log" || true)"
            if [ -n "$transient_line" ] && [ "$attempt" -lt 3 ] && [ "$SECONDS" -lt 1200 ]; then
                echo "[squire] ==> transient failure (${transient_line}), retry ${attempt} of 2 in $((20 * attempt)) seconds"
                sleep $((20 * attempt))
                attempt=$((attempt + 1))
                continue
            fi
            echo "oracle-image-publish: the build failed; the last lines of its log follow." >&2
            tail -n 20 "$log" >&2
            exit 1
        fi
        return 0
    done
}

if [ "$assemble" -eq 0 ]; then
    if [ "$flavour" = sail ]; then
        # Sail's runtime Dockerfiles ship inside the laravel/sail package, so
        # fetch the package into a throwaway working container the way
        # scripts/oracle-image-build.sh does with a throwaway Composer project.
        # The image is named in full without a transport prefix: buildah's
        # docker:// transport refuses a reference with both a tag and a digest
        # ("invalid reference format"), while a plain name keeps the tag
        # readable and pulls by the digest.
        echo "[squire] ==> fetching laravel/sail into a throwaway container"
        sail_ctr="$(buildah "${STORAGE[@]}" from docker.io/library/composer:2.11.1@sha256:8de2184c6de224f4689e8f80ed5f5edaf0030b6b8b7839a22a2bcb6722ac87d0)"
        buildah "${STORAGE[@]}" run --isolation=chroot --workingdir /app "$sail_ctr" \
            composer require laravel/sail --no-interaction --quiet
        sail_mp="$(buildah "${STORAGE[@]}" mount "$sail_ctr")"
        mkdir -p "$workdir/sail-runtime"
        cp -r "$sail_mp/app/vendor/laravel/sail" "$workdir/sail-runtime/sail"
        buildah "${STORAGE[@]}" umount "$sail_ctr"
        buildah "${STORAGE[@]}" rm "$sail_ctr"
    fi

    for arch in "${build_order[@]}"; do
        platform="linux/${arch}"
        echo "[squire] ==> building ${flavour} ${php_line} for ${platform}"
        case "$flavour" in
        sail)
            runtime_dir="$workdir/sail-runtime/sail/runtimes/${php_line}"
            base_image="squire/sail-base:${php_line}-${arch}"
            run_bud "$workdir/sail-base-${arch}.log" "$arch" \
                --platform "$platform" \
                --build-arg WWWGROUP=1000 \
                -f "$runtime_dir/Dockerfile" \
                -t "$base_image" \
                "$runtime_dir"
            run_bud "$workdir/oracle-sail-${arch}.log" "$arch" \
                --platform "$platform" \
                --build-arg "SAIL_BASE=${base_image}" \
                -f "$repo_root/images/oracle/sail.Dockerfile" \
                -t "squire/oracle-sail:${php_line}-${arch}" \
                "$repo_root"
            ;;
        parity)
            run_bud "$workdir/oracle-parity-${arch}.log" "$arch" \
                --platform "$platform" \
                --build-arg "PHP_IMAGE=${php_image}" \
                -f "$repo_root/images/oracle/parity.Dockerfile" \
                -t "squire/oracle-parity:${php_line}-${arch}" \
                "$repo_root"
            ;;
        esac
    done
fi

if [ "$stage" -eq 1 ]; then
    # Stage mode pushes the single-arch image, not a list.
    if [ "$dry_run" -eq 1 ]; then
        tag_part="$tag"
        if [ -z "$tag" ]; then
            tag_part="<tag>"
        fi
        echo "Would stage ${registry_image}-oracle-${flavour}:${php_line}-${tag_part}-${build_order[0]}"
        exit 0
    fi
    login_to_registry
    stage_reference="${registry_image}-oracle-${flavour}:${php_line}-${tag}-${build_order[0]}"
    echo "[squire] ==> pushing ${stage_reference}"
    digest_file="$workdir/stage-digest.txt"
    buildah "${STORAGE[@]}" push "${push_args[@]}" --digestfile "$digest_file" \
        "squire/oracle-${flavour}:${php_line}-${build_order[0]}" \
        "docker://${stage_reference}"
    staged_digest="$(cat "$digest_file")"
    echo "Staged ${stage_reference} (linux/${build_order[0]}) digest: ${staged_digest}"
    exit 0
fi

if [ "$assemble" -eq 1 ]; then
    login_to_registry
fi

echo "[squire] ==> assembling the manifest list"
list_name="squire-oracle-${flavour}-${php_line}"
buildah "${STORAGE[@]}" manifest create "$list_name"
if [ "$assemble" -eq 1 ]; then
    # The staged halves live in the registry, so each is added by its docker://
    # reference, in the order amd64, arm64.
    for arch in "${build_order[@]}"; do
        buildah "${STORAGE[@]}" manifest add "${push_args[@]}" "$list_name" \
            "docker://${registry_image}-oracle-${flavour}:${php_line}-${tag}-${arch}"
    done
else
    for arch in "${build_order[@]}"; do
        buildah "${STORAGE[@]}" manifest add "$list_name" "squire/oracle-${flavour}:${php_line}-${arch}"
    done
fi

# The digest of the list as pushed: push the list alone (no image blobs) to a
# local OCI directory and read it back from index.json. buildah manifest push
# does not print or write the digest for a manifest list.
mkdir -p "$workdir/list"
buildah "${STORAGE[@]}" manifest push --all=false "$list_name" "oci:${workdir}/list" >/dev/null
list_digest="$(sed -n 's/.*"digest":"\([^"]*\)".*/\1/p' "$workdir/list/index.json")"
if [ -z "$list_digest" ]; then
    echo "oracle-image-publish: could not read the list digest from index.json" >&2
    exit 1
fi

if [ "$dry_run" -eq 1 ]; then
    echo "[squire] dry run: built ${flavour} ${php_line} for $(printf 'linux/%s ' "${build_order[@]}")and assembled the list."
    echo "Would push ${registry_image}-oracle-${flavour}:${php_line}-<tag> (and :${php_line}) digest: ${list_digest}"
    exit 0
fi

if [ "$assemble" -eq 0 ]; then
    login_to_registry
fi

for reference_suffix in "${php_line}-${tag}" "${php_line}"; do
    reference="${registry_image}-oracle-${flavour}:${reference_suffix}"
    echo "[squire] ==> pushing ${reference}"
    buildah "${STORAGE[@]}" manifest push --all "${push_args[@]}" "$list_name" "docker://${reference}"
    echo "Pushed ${reference} ($(printf 'linux/%s ' "${build_order[@]}" | sed 's/ $//')) digest: ${list_digest}"
done
