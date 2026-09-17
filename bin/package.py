#!/usr/bin/env python3
"""Build a WordPress-installable archive without development files."""
from pathlib import Path
from zipfile import ZIP_DEFLATED, ZipFile

root = Path(__file__).resolve().parent.parent
files = [
    root / "remote-data-blocks-livetennis.php",
    root / "README.md",
    root / "LICENSE",
    *sorted((root / "inc").glob("*.php")),
]
destination = root / "dist" / "remote-data-blocks-livetennis.zip"
destination.parent.mkdir(exist_ok=True)
with ZipFile(destination, "w", ZIP_DEFLATED) as archive:
    for source in files:
        archive.write(source, Path("remote-data-blocks-livetennis") / source.relative_to(root))
print(f"{destination}: {len(files)} files")
