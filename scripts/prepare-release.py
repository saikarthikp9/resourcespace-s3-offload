#!/usr/bin/env python3
"""Increment the plugin manifest version for a release."""
import re
import sys
from pathlib import Path

manifest = Path('s3_offload/s3_offload.yaml')
text = manifest.read_text()
matches = list(re.finditer(r'^version: (0|[1-9]\d*)\.(0|[1-9]\d*)\.(0|[1-9]\d*)$', text, re.MULTILINE))
if len(sys.argv) != 2 or sys.argv[1] not in ('patch', 'minor', 'major') or len(matches) != 1:
    sys.exit('Expected patch, minor, or major and exactly one semantic version in the plugin manifest.')
major, minor, patch = map(int, matches[0].groups())
if sys.argv[1] == 'major':
    major, minor, patch = major + 1, 0, 0
elif sys.argv[1] == 'minor':
    minor, patch = minor + 1, 0
else:
    patch += 1
version = f'{major}.{minor}.{patch}'
manifest.write_text(text[:matches[0].start()] + f'version: {version}' + text[matches[0].end():])
print(version)
