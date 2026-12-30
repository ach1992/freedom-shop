#!/usr/bin/env python3
"""Build a private per-installation Solar map from a local ACh packs.json.

Only reads Telegram sticker metadata. No messages or configuration writes.
Provide the dedicated verification bot token on stdin, keep stdout private.
"""
import json
from pathlib import Path
import re
import sys
import urllib.parse
import urllib.request

def build(packs, lookup):
    names = json.loads(Path(__file__).with_name("solar_glyphs.json").read_text())
    body, inline = packs["AChSolarLine"], packs["AChSolarOutline"]
    expected = {}
    for pack, repaint in ((body, False), (inline, True)):
        for key in names.values():
            sticker = pack["ids"][key]
            if not isinstance(sticker, str) or not re.fullmatch("[1-9][0-9]{0,19}", sticker):
                raise ValueError("invalid sticker identifier")
            expected[sticker] = (pack["name"], repaint)
    alternatives = {}
    ids = sorted(expected)
    for offset in range(0, len(ids), 100):
        for row in lookup(ids[offset:offset+100]):
            identifier = row["custom_emoji_id"]
            if (row["set_name"], row.get("needs_repainting", False)) != expected[identifier]:
                raise ValueError("unexpected sticker set or color mode")
            if not row.get("emoji") or row.get("type") != "custom_emoji":
                raise ValueError("missing custom emoji alternative")
            alternatives[identifier] = row["emoji"]
    if set(alternatives) != set(expected):
        raise ValueError("incomplete verification")
    line = {g: body["ids"][name] for g, name in names.items()}
    return {
        "catalog_emoji_enabled": True,
        "premium_emoji_ids": line,
        "rich_label_icons": {g: {"id": i, "emoji": alternatives[i]} for g, i in line.items()},
        "inline_emoji_ids": {g: inline["ids"][name] for g, name in names.items()},
    }


def main():
    if len(sys.argv) != 2:
        raise SystemExit("usage: solar_icons.py packs.json < token-file > private-map.json")
    token = sys.stdin.readline().strip()
    if not re.fullmatch(r"[0-9]+:[A-Za-z0-9_-]+", token):
        raise SystemExit("invalid verification token")

    def lookup(batch):
        form = urllib.parse.urlencode({"custom_emoji_ids": json.dumps(batch)}).encode()
        endpoint = "https://api.telegram.org/bot" + token + "/getCustomEmojiStickers"
        with urllib.request.urlopen(endpoint, data=form, timeout=15) as response:
            return json.load(response)["result"]

    try:
        result = build(json.loads(Path(sys.argv[1]).read_text())["packs"], lookup)
    except Exception as error:
        raise SystemExit("Solar verification failed: " + type(error).__name__) from None
    print(json.dumps(result, ensure_ascii=False, indent=2))


if __name__ == "__main__":
    main()
