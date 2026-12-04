#!/bin/sh
# Builds the Z-Push .deb or .rpm packages from this source tree.
#
# Usage: build/build-packages.sh deb|rpm [version]
#
#   version  defaults to the contents of src/version (e.g. 2.8.0)
#
# Needs debhelper and dpkg-dev (deb) or rpm-build (rpm).
# The packages are written to build/out/.

set -e

TYPE="$1"
ROOT=$(cd "$(dirname "$0")/.." && pwd)
VERSION="${2:-$(head -n1 "$ROOT/src/version")}"
OUT="$ROOT/build/out"
WORK=$(mktemp -d)
trap 'rm -rf "$WORK"' EXIT

case "$VERSION" in
    ''|*[!0-9.]*) echo "Invalid version '$VERSION'" >&2; exit 1 ;;
esac

mkdir -p "$OUT"
SRC="$WORK/z-push-$VERSION"
mkdir -p "$SRC"
# Copy the tree without git metadata and earlier build output
(cd "$ROOT" && tar --exclude=.git --exclude=build/out -cf - .) | (cd "$SRC" && tar -xf -)
echo "$VERSION" > "$SRC/src/version"

case "$TYPE" in
    deb)
        mkdir -p "$SRC/debian"
        for f in "$SRC"/build/deb/debian.*; do
            cp -p "$f" "$SRC/debian/${f##*/debian.}"
        done
        chmod +x "$SRC/debian/rules"
        cat > "$SRC/debian/changelog" <<EOF
z-push ($VERSION-1) unstable; urgency=medium

  * Z-Push $VERSION, see https://github.com/Z-Hub/Z-Push/releases/tag/$VERSION

 -- $(sed -n 's/^Maintainer: //p' "$SRC/debian/control")  $(date -R)
EOF
        (cd "$SRC" && dpkg-buildpackage -us -uc -b)
        mv "$WORK"/*.deb "$OUT/"
        ;;
    rpm)
        mkdir -p "$WORK/rpmbuild/SOURCES" "$WORK/rpmbuild/SPECS"
        (cd "$WORK" && tar -czf "rpmbuild/SOURCES/z-push-$VERSION.tar.gz" "z-push-$VERSION")
        sed "s/^Version:.*/Version:    $VERSION/" "$SRC/build/rpm/z-push.spec" > "$WORK/rpmbuild/SPECS/z-push.spec"
        rpmbuild --define "_topdir $WORK/rpmbuild" -bb "$WORK/rpmbuild/SPECS/z-push.spec"
        find "$WORK/rpmbuild/RPMS" -name '*.rpm' -exec mv {} "$OUT/" \;
        ;;
    *)
        echo "Usage: $0 deb|rpm [version]" >&2
        exit 1
        ;;
esac

ls -1 "$OUT"
