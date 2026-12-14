#!/usr/bin/env bash
# SIP-0096: audit hardcoded user-facing strings in PHP views and JS bundles.
# Also verifies that source text inside Yii::t('app', '...') is English.
# Usage: bash scripts/check-i18n-source-strings.sh
# Exit 0 = clean, Exit 1 = violations found.

set -euo pipefail

ROOT="$(cd "$(dirname "$0")/.." && pwd)"

VIOLATIONS=0

# Italian accent characters
ACCENT_PAT="[àèìòùáéíóúÀÈÌÒÙ]"

# Italian determiners/prepositions that strongly indicate Italian source text in Yii::t.
# "per" excluded (ambiguous with English). Focus on unambiguously Italian markers.
ITALIAN_SOURCE_PAT="(^| )(il |lo |la |le |gli |un |uno |una |del |della |dello |delle |dei |degli |è |non |con |che |sono |ha |al |alla )"

check_file() {
    local file="$1"
    while IFS= read -r line; do
        # Strip leading line-number prefix (e.g. "780:")
        code="${line#*:}"
        # Skip PHP/JS/HTML comment lines and trailing inline comments.
        echo "$code" | grep -qE '^\s*(//|#|\*|/\*|<!--)' && continue
        code="${code%%//*}"
        # Skip Yii::t lines (already wrapped)
        echo "$code" | grep -qF 'Yii::t(' && continue
        # Exclude non-UI console/internal strings
        echo "$code" | grep -qF '$this->stdout(' && continue
        echo "$code" | grep -qF 'resolveAsLost(' && continue
        echo "$code" | grep -qF 'result_note' && continue
        echo "$code" | grep -qF '$this->stderr(' && continue
        [[ "$code" =~ $ACCENT_PAT ]] || continue
        echo "  ACCENT  $file: $line"
        VIOLATIONS=$((VIOLATIONS + 1))
    done < <(grep -n "$ACCENT_PAT" "$file" 2>/dev/null)
}

check_view_text_nodes() {
    local file="$1"
    while IFS= read -r line; do
        echo "$line" | grep -qE 'Yii::t|Html::|<\?=|GOLD MANAGER|register(Js|Css)|<code|<!--' && continue
        echo "  VIEW_TEXT  $file: $line"
        VIOLATIONS=$((VIOLATIONS + 1))
    done < <(grep -nP '>\s*[A-ZÀ-ÿ][A-Za-zÀ-ÿ]+(?:\s+[A-Za-zÀ-ÿ][A-Za-zÀ-ÿ]+)+[.!?:]?\s*<' "$file" 2>/dev/null || true)
}

check_js_visible_literals() {
    local file="$1"
    local pattern="(textContent|innerText)\\s*=\\s*['\\\"][A-Za-zÀ-ÿ]|innerHTML\\s*=\\s*['\\\"][^'\\\"]*>\\s*[A-Za-zÀ-ÿ]|\\b(confirm|alert)\\(\\s*['\\\"][A-Za-zÀ-ÿ]"
    while IFS= read -r line; do
        echo "$line" | grep -qE '^\s*(//|\*|/\*)' && continue
        echo "  JS_TEXT  $file: $line"
        VIOLATIONS=$((VIOLATIONS + 1))
    done < <(grep -nP "$pattern" "$file" 2>/dev/null || true)
}

check_yiit_source() {
    local file="$1"
    # Extract source strings from Yii::t('app', '...') and flag Italian ones
    while IFS= read -r src; do
        if echo "$src" | grep -qiP "$ITALIAN_SOURCE_PAT"; then
            echo "  ITALIAN_SOURCE  $file: Yii::t source appears Italian: '$src'"
            VIOLATIONS=$((VIOLATIONS + 1))
        fi
    done < <(grep -oP "Yii::t\('app',\s*'\K[^']+" "$file" 2>/dev/null || true)
}

echo "=== SIP-0096 i18n audit ==="
echo ""

echo "--- controllers ---"
while IFS= read -r f; do
    check_file "$f"
    check_yiit_source "$f"
done < <(find "$ROOT/controllers" -name "*.php")

echo "--- components (excluding WorldData) ---"
while IFS= read -r f; do
    [[ "$f" == *WorldData* ]] && continue
    check_file "$f"
    check_yiit_source "$f"
done < <(find "$ROOT/components" -name "*.php")

echo "--- commands (excluding stdout/stderr/console-only) ---"
while IFS= read -r f; do
    check_file "$f"
    check_yiit_source "$f"
done < <(find "$ROOT/commands" -name "*.php")

echo "--- views ---"
while IFS= read -r f; do
    check_file "$f"
    check_yiit_source "$f"
done < <(find "$ROOT/views" -name "*.php")

echo "--- JavaScript bundles ---"
while IFS= read -r f; do
    check_file "$f"
    check_js_visible_literals "$f"
done < <(find "$ROOT/web/bundles" -name "*.js" ! -name "*.min.js")

echo "--- raw multi-word view text ---"
while IFS= read -r f; do
    check_view_text_nodes "$f"
done < <(find "$ROOT/views" -name "*.php")

echo ""
if [ "$VIOLATIONS" -eq 0 ]; then
    echo "✓ No i18n violations found."
    exit 0
else
    echo "✗ $VIOLATIONS violation(s) found. Wrap strings in Yii::t('app', 'English source text')."
    exit 1
fi
