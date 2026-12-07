#!/usr/bin/env python3
"""Compatibility entrypoint; implementation lives in admin/plugin/games/scripts."""
from pathlib import Path
import runpy
import sys
if __name__ == "__main__":
    script = Path(__file__).resolve().parents[1] / "plugin/games/scripts/enrich-game-descriptions.py"
    sys.path.insert(0, str(script.parent))
    runpy.run_path(str(script), run_name="__main__")
