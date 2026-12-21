#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
"""Previews the texts of appinfo/info.xml (name, summary, description in every language) as an HTML page.

The App Store renders the description as Markdown; this is a rough imitation of that listing, not the store's own
rendering. Usage: tools/preview-appinfo.py [--open] [info.xml]   (writes build/appinfo-preview.html)
"""
import html
import re
import subprocess
import sys
import xml.etree.ElementTree as ET
from pathlib import Path

XML_LANG = '{http://www.w3.org/XML/1998/namespace}lang'


def inline(text: str) -> str:
    """**bold**, *italic*, `code` and [text](url) in already escaped text."""
    text = re.sub(r'`([^`]+)`', r'<code>\1</code>', text)
    text = re.sub(r'\*\*([^*]+)\*\*', r'<strong>\1</strong>', text)
    text = re.sub(r'(?<![\w*])\*([^*\n]+)\*(?![\w*])', r'<em>\1</em>', text)
    return re.sub(r'\[([^\]]+)\]\((https?://[^)\s]+)\)', r'<a href="\2">\1</a>', text)


def markdown(text: str) -> str:
    """Paragraphs, "- " lists and the inline marks above: all the description uses."""
    out, items, paragraph = [], [], []

    def flush() -> None:
        if items:
            out.append('<ul>' + ''.join(f'<li>{inline(html.escape(i))}</li>' for i in items) + '</ul>')
            items.clear()
        if paragraph:
            out.append('<p>' + inline(html.escape(' '.join(paragraph))) + '</p>')
            paragraph.clear()

    for line in text.strip().splitlines():
        line = line.strip()
        if not line:
            flush()
        elif line.startswith(('- ', '* ')):
            if paragraph:
                flush()
            items.append(line[2:])
        else:
            if items:
                flush()
            paragraph.append(line)
    flush()
    return '\n'.join(out)


def texts(root: ET.Element, tag: str) -> dict[str, str]:
    """language -> text of every <tag> (no lang attribute = English)."""
    return {(e.get('lang') or e.get(XML_LANG) or 'en'): (e.text or '').strip() for e in root.findall(tag)}


def page(root: ET.Element) -> str:
    name = (root.findtext('name') or '').strip()
    summaries = texts(root, 'summary')
    descriptions = texts(root, 'description')
    sections = []
    for lang in sorted(set(summaries) | set(descriptions), key=lambda code: (code != 'en', code)):
        sections.append(
            f'<section><h2 class="lang">{html.escape(lang)}</h2>'
            f'<p class="summary">{html.escape(summaries.get(lang, "(no summary)"))}</p>'
            f'<div class="description">{markdown(descriptions.get(lang, "(no description)"))}</div></section>'
        )
    return f"""<!DOCTYPE html>
<html><head><meta charset="utf-8"><title>{html.escape(name)}: info.xml preview</title>
<style>
body {{ font: 16px/1.5 system-ui, sans-serif; max-width: 760px; margin: 2rem auto; padding: 0 1rem; color: #222; }}
h1 {{ margin-bottom: .2rem; }} .note {{ color: #777; font-size: .85rem; }}
section {{ border-top: 1px solid #ddd; margin-top: 1.5rem; padding-top: .5rem; }}
.lang {{ font-size: .8rem; text-transform: uppercase; color: #0082c9; letter-spacing: .05em; }}
.summary {{ font-size: 1.1rem; color: #555; }} code {{ background: #f0f0f0; padding: 0 .25em; border-radius: 3px; }}
</style></head><body>
<h1>{html.escape(name)}</h1>
<p class="note">Rough preview of the texts in info.xml (the App Store renders the description as Markdown).</p>
{''.join(sections)}
</body></html>
"""


def main() -> None:
    args = [a for a in sys.argv[1:] if a != '--open']
    source = Path(args[0]) if args else Path(__file__).resolve().parent.parent / 'appinfo' / 'info.xml'
    target = source.resolve().parent.parent / 'build' / 'appinfo-preview.html'
    target.parent.mkdir(exist_ok=True)
    target.write_text(page(ET.parse(source).getroot()), encoding='utf-8')
    print(target)
    if '--open' in sys.argv:
        subprocess.run(['xdg-open', str(target)], check=False)


if __name__ == '__main__':
    main()
