#!/usr/bin/env python3
# SPDX-License-Identifier: AGPL-3.0-or-later
# Generates the draw.io test diagrams in the format the Joplin draw.io plugin stores: an SVG (or PNG)
# picture with the diagram (mxfile XML) embedded. Run from this folder: python3 make.py
import base64, io, struct, urllib.parse, zlib
from xml.sax.saxutils import escape, quoteattr

def mxfile(pages):
    diagrams = ''.join(
        f'<diagram id="page{i}" name={quoteattr(name)}><mxGraphModel dx="800" dy="600" grid="1" gridSize="10" '
        f'page="1" pageWidth="827" pageHeight="1169"><root><mxCell id="0"/><mxCell id="1" parent="0"/>{cells}</root>'
        f'</mxGraphModel></diagram>' for i, (name, cells) in enumerate(pages))
    return f'<mxfile host="Embed" agent="JoplinNC test" version="24.7.17" pages="{len(pages)}">{diagrams}</mxfile>'

def box(id, label, x, y, w=120, h=60, style='rounded=1;whiteSpace=wrap;html=1;'):
    return (f'<mxCell id="{id}" value={quoteattr(label)} style="{style}" vertex="1" parent="1">'
            f'<mxGeometry x="{x}" y="{y}" width="{w}" height="{h}" as="geometry"/></mxCell>')

def edge(id, src, dst, label=''):
    return (f'<mxCell id="{id}" value={quoteattr(label)} style="edgeStyle=orthogonalEdgeStyle;rounded=0;html=1;endArrow=block;" '
            f'edge="1" parent="1" source="{src}" target="{dst}"><mxGeometry relative="1" as="geometry"/></mxCell>')

def svg(width, height, content, shapes):
    return ('<?xml version="1.0" encoding="UTF-8"?>\n'
            '<!DOCTYPE svg PUBLIC "-//W3C//DTD SVG 1.1//EN" "http://www.w3.org/Graphics/SVG/1.1/DTD/svg11.dtd">\n'
            f'<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" version="1.1" '
            f'width="{width}px" height="{height}px" viewBox="-0.5 -0.5 {width} {height}" content="{escape(content, {chr(34): "&quot;"})}">'
            f'<defs/><g>{shapes}</g></svg>\n')

def rect(x, y, w, h, label, fill='#dae8fc', stroke='#6c8ebf', rx=9):
    return (f'<rect x="{x}" y="{y}" width="{w}" height="{h}" rx="{rx}" fill="{fill}" stroke="{stroke}"/>'
            f'<text x="{x + w / 2}" y="{y + h / 2 + 5}" text-anchor="middle" font-family="Helvetica" font-size="14">{escape(label)}</text>')

def arrow(x1, y1, x2, y2):
    return (f'<path d="M {x1} {y1} L {x2} {y2}" fill="none" stroke="#000"/>'
            f'<path d="M {x2} {y2} l -8 -4 l 0 8 z" fill="#000" stroke="#000" transform="rotate({0 if y1 == y2 else 90} {x2} {y2})"/>')

def png(width, height, pixel, text_chunks=()):
    raw = b''.join(b'\0' + b''.join(bytes(pixel(x, y)) for x in range(width)) for y in range(height))
    def chunk(kind, data):
        return struct.pack('>I', len(data)) + kind + data + struct.pack('>I', zlib.crc32(kind + data))
    out = b'\x89PNG\r\n\x1a\n' + chunk(b'IHDR', struct.pack('>IIBBBBB', width, height, 8, 2, 0, 0, 0))
    for key, value in text_chunks:
        out += chunk(b'tEXt', key.encode() + b'\0' + value.encode('latin-1'))
    return out + chunk(b'IDAT', zlib.compress(raw, 9)) + chunk(b'IEND', b'')

# 1. Simple: two boxes and an arrow
content = mxfile([('Page-1', box('a', 'Start', 40, 40) + box('b', 'End', 240, 40) + edge('e', 'a', 'b'))])
open('simple.drawio.svg', 'w').write(svg(400, 140, content,
    rect(40, 40, 120, 60, 'Start') + rect(240, 40, 120, 60, 'End') + arrow(160, 70, 240, 70)))

# 2. Complex: two pages, swimlane, decision, umlauts and emoji, many cells
cells = (box('lane', 'Ablauf äöü 🚀', 20, 20, 560, 380, 'swimlane;html=1;startSize=30;')
         + ''.join(box(f's{i}', f'Schritt {i} – Größe', 40 + (i % 3) * 180, 70 + (i // 3) * 110) for i in range(6))
         + box('d', 'OK?', 240, 300, 100, 80, 'rhombus;whiteSpace=wrap;html=1;fillColor=#fff2cc;')
         + ''.join(edge(f'e{i}', f's{i}', f's{i + 1}', 'weiter' if i == 2 else '') for i in range(5))
         + edge('e5', 's5', 'd', 'prüfen'))
page2 = box('n', '<b>Notiz</b><br>mit &lt;HTML&gt; &amp; Zeilenumbruch', 40, 40, 200, 80, 'shape=note;whiteSpace=wrap;html=1;')
content = mxfile([('Übersicht', cells), ('Seite 2 – Details', page2)])
shapes = '<rect x="20" y="20" width="560" height="380" fill="#fff" stroke="#000"/>'
shapes += '<text x="300" y="42" text-anchor="middle" font-family="Helvetica" font-size="14" font-weight="bold">Ablauf äöü 🚀</text>'
for i in range(6):
    shapes += rect(40 + (i % 3) * 180, 70 + (i // 3) * 110, 120, 60, f'Schritt {i} – Größe', '#d5e8d4', '#82b366')
shapes += '<path d="M 290 300 L 340 340 L 290 380 L 240 340 Z" fill="#fff2cc" stroke="#d6b656"/>'
shapes += '<text x="290" y="345" text-anchor="middle" font-family="Helvetica" font-size="14">OK?</text>'
open('complex.drawio.svg', 'w').write(svg(600, 420, content, shapes))

# 3. Diagram that contains a PNG picture (embedded as data: URL, like draw.io does)
icon = png(48, 48, lambda x, y: (40, 90 + y * 3, 200) if (x - 24) ** 2 + (y - 24) ** 2 < 400 else (255, 255, 255))
b64 = base64.b64encode(icon).decode()
content = mxfile([('Page-1', box('img', '', 40, 30, 48, 48, f'shape=image;verticalLabelPosition=bottom;aspect=fixed;image=data:image/png,{b64};')
                   + box('t', 'Logo mit Bild', 140, 24) + edge('e', 'img', 't'))])
shapes = (f'<image x="40" y="30" width="48" height="48" xlink:href="data:image/png;base64,{b64}" preserveAspectRatio="none"/>'
          + rect(140, 24, 120, 60, 'Logo mit Bild') + arrow(88, 54, 140, 54))
open('with-picture.drawio.svg', 'w').write(svg(300, 110, content, shapes))
open('icon.png', 'wb').write(icon)

# 4. A diagram saved as PNG (draw.io keeps the diagram in a tEXt chunk "mxfile")
content = mxfile([('Page-1', box('p', 'PNG-Diagramm', 20, 20) + box('q', 'Ziel', 200, 20) + edge('e', 'p', 'q'))])
def pixel(x, y):
    inside = lambda bx: bx <= x < bx + 120 and 20 <= y < 80
    return (218, 232, 252) if inside(20) or inside(200) else (0, 0, 0) if 140 <= x < 200 and y == 50 else (255, 255, 255)
open('flow.drawio.png', 'wb').write(png(340, 100, pixel, [('mxfile', urllib.parse.quote(content, safe=''))]))
print('ok')
