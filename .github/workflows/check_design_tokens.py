#!/usr/bin/env python3
"""Fail when the engine uses a Tailwind colour class no docs/design-tokens.json token documents."""

import json
import re
import sys
from pathlib import Path

# shortcut: misses arbitrary values (bg-[#fff]), classes built at runtime, side borders
# (border-t-*), shadow/accent/caret/decoration colours and the console's own palettes;
# widen CLASS if those appear.
SOURCES = ("addon",)
SUFFIXES = (".hbs", ".js")
TOKENS = Path("docs/design-tokens.json")
HUES = (
    "slate|gray|zinc|neutral|stone|red|orange|amber|yellow|lime|green|emerald"
    "|teal|cyan|sky|blue|indigo|violet|purple|fuchsia|pink|rose"
)
UTILITIES = "text|bg|border|divide|ring|outline|placeholder|fill|stroke|from|via|to"
# A colour utility with its variant prefixes (dark:, hover:) and opacity (/30) kept,
# so dark:bg-gray-900 does not approve bg-gray-900.
CLASS = re.compile(
    r"(?<![\w-])((?:[a-z-]+:)*(?:" + UTILITIES + r")-"
    r"(?:(?:" + HUES + r")-\d{2,3}|white|black)(?:/\d{1,3})?)(?![\w/-])"
)


def documented() -> set[str]:
    """Return the colour classes named in the colour tokens' usage notes."""
    try:
        tokens = json.loads(TOKENS.read_text(encoding="utf-8"))["color"]["tokens"]
    except (OSError, json.JSONDecodeError, KeyError, TypeError) as exc:
        print(f"{TOKENS}: {exc}", file=sys.stderr)
        sys.exit(1)
    return {match for token in tokens for match in CLASS.findall(str(token.get("usage", "")))}


def main() -> None:
    """Print every undocumented colour class in SOURCES and exit 1 if there is one."""
    known = documented()
    missing = []
    for root in SOURCES:
        for path in sorted(Path(root).rglob("*")):
            if path.suffix not in SUFFIXES:
                continue
            for number, line in enumerate(path.read_text(encoding="utf-8").splitlines(), 1):
                missing.extend(
                    f"{path}:{number}: {name}" for name in CLASS.findall(line) if name not in known
                )

    if missing:
        print("Colour classes that no token in docs/design-tokens.json documents.", file=sys.stderr)
        print(
            "Use a documented class (see docs/DESIGN.md), or add the class to a token's usage:",
            file=sys.stderr,
        )
        print("\n".join(missing), file=sys.stderr)
        sys.exit(1)
    print(f"every colour class in {', '.join(SOURCES)} is a documented token")


if __name__ == "__main__":
    main()
