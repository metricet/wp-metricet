#!/usr/bin/env bash
#
# Builds and checks the plugin zip.
#
#   bin/build-zip.sh --target=wporg   For wordpress.org: no own updater, no iframe page.
#   bin/build-zip.sh --target=site    For metricet.com: updates itself from there.
#
# Result: dist/<target>/metricet/ and dist/metricet-<version>-<target>.zip
set -euo pipefail

cd "$(dirname "$0")/.."

target=''
for arg in "$@"; do
	case "$arg" in
		--target=wporg | --target=site) target="${arg#--target=}" ;;
		*) echo "Unknown option: $arg" >&2; exit 2 ;;
	esac
done
[ -n "$target" ] || { echo 'Usage: bin/build-zip.sh --target=wporg|site' >&2; exit 2; }

fail() { echo "FAILED: $1" >&2; exit 1; }

# ------------------------------------------------------------------ build

out="dist/$target/metricet"
rm -rf "dist/$target"
mkdir -p "$out"
# Named one by one: a new file in the repository does not get shipped by accident.
cp -R metricet.php uninstall.php readme.txt LICENSE includes assets languages "$out/"
find "$out" -name '.*' -type f -delete

if [ "$target" = wporg ]; then
	rm "$out/includes/class-metricet-updater.php" "$out/includes/class-metricet-embed.php" "$out/assets/embed.js"
	sed '/^ \* Update URI:/d' metricet.php > "$out/metricet.php"
else
	cp server.php "$out/"
fi

# ----------------------------------------------------------------- checks

version="$(sed -n 's/^ \* Version: *//p' "$out/metricet.php")"
[ -n "$version" ] || fail 'metricet.php has no version.'
grep -qF "define( 'METRICET_VERSION', '$version' );" "$out/metricet.php" || fail "METRICET_VERSION is not $version."
grep -qx "Stable tag: $version" "$out/readme.txt" || fail "The stable tag in readme.txt is not $version."
grep -qx "= $version =" "$out/readme.txt" || fail "readme.txt has no changelog for $version."
for field in 'Requires at least' 'Requires PHP'; do
	[ "$(sed -n "s/^ \* $field: *//p" "$out/metricet.php")" = "$(sed -n "s/^$field: *//p" "$out/readme.txt")" ] || fail "\"$field\" differs between metricet.php and readme.txt."
done

tags="$(sed -n 's/^Tags: *//p' "$out/readme.txt" | tr ',' '\n' | grep -c .)"
[ "$tags" -le 5 ] || fail "readme.txt has $tags tags; wordpress.org uses 5."
short="$(awk 'NR > 1 && /^$/ { blank = 1; next } blank { print; exit }' "$out/readme.txt")"
[ "${#short}" -le 150 ] || fail "The short description has ${#short} characters; the limit is 150."

while IFS= read -r file; do
	php -l "$file" > /dev/null || fail "Syntax error in $file."
	grep -qE "defined\( '(ABSPATH|WP_UNINSTALL_PLUGIN)' \)" "$file" || fail "$file can be opened directly."
done < <(find "$out" -name '*.php')

# Every address in the code must be explained in the readme.
while IFS= read -r host; do
	case "$host" in
		www.w3.org | www.gnu.org | wordpress.org) ;; # XML namespace, licence, links.
		*) grep -qF "${host#www.}" "$out/readme.txt" || fail "The code names $host, but readme.txt does not." ;;
	esac
done < <(grep -rhoE "https?://[a-z0-9.-]+\.[a-z]{2,}" "$out" --include='*.php' --include='*.js' --include='*.css' | sed -E 's#https?://##' | sort -u)

if [ "$target" = wporg ]; then
	! grep -rqE 'Update URI|site_transient_update_plugins|update_plugins_' "$out" --include='*.php' || fail 'The wordpress.org build must not update itself (guideline 8).'
	! grep -rqiE '<iframe|createElement\( *.iframe' "$out" --include='*.php' --include='*.js' || fail 'The wordpress.org build must not show admin pages in an iframe (guideline 8).'
fi

command -v msgfmt > /dev/null && { msgfmt --check -o /dev/null "$out/languages/metricet-fa_IR.po" 2> /dev/null || fail 'The Persian translation has an error.'; }

zip="metricet-$version-$target.zip"
rm -f "dist/$zip"
( cd "dist/$target" && zip -qrX "../$zip" metricet )
echo "OK dist/$zip ($(find "$out" -type f | wc -l | tr -d ' ') files, $(($(wc -c < "dist/$zip") / 1024)) KB)"
