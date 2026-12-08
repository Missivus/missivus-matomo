#!/usr/bin/env bash
#
# Missivus — send Matomo email through the Microsoft Graph API.
# @license https://www.gnu.org/licenses/gpl-3.0.html GPL v3 or later
#
# Builds dist/Missivus-<version>.zip from the last commit, in Docker, and prints its path.
# .github/workflows/release.yml runs it for every tag; it works the same on a laptop. The Matomo
# Marketplace does not use this zip: it builds its own from the tag.
#
#     tools/build-release.sh 0.1.7
#
# It refuses if <version> is not the version inside the package. One commit always gives the same
# bytes, so the SHA-256 of a dry run is the SHA-256 of the release.

set -euo pipefail
cd "$(dirname "${BASH_SOURCE[0]}")/.."

# The image is only a toolbox here: it has bash and zip. Pinned by digest.
image=composer:2@sha256:faffbcaa22e8687143d4d26d474105f78a9ab13cd2835e3292b52d2768d75e50

version="${1:?usage: $0 <version>}"
package="dist/Missivus-$version.zip"
stamp="$(TZ=UTC0 git log -1 --format=%cd --date=format-local:%Y%m%d%H%M.%S)"

work="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/missivus-release.XXXXXX")"
trap 'rm -rf "$work"' EXIT
mkdir "$work/plugin"
git archive HEAD | tar -xf - -C "$work/plugin"

docker run --rm --network none --user "$(id -u):$(id -g)" -e STAMP="$stamp" \
  -v "$work/plugin:/app" -w /app "$image" bash tools/build-zip.sh >&2

[ -f "$work/plugin/$package" ] || { echo "This commit is not version $version" >&2; exit 1; }
inside="$(unzip -p "$work/plugin/$package" Missivus/plugin.json | jq -r .version)"
[ "$inside" = "$version" ] || { echo "The package says $inside, not $version" >&2; exit 1; }

mkdir -p dist
cp "$work/plugin/$package" "$package"
echo "$package"
