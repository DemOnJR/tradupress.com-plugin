"""Check that a version is ready to release and print its changelog as release notes (Markdown).
Usage: python3 -I bin/release-info.py 0.2.2"""
import os, re, sys

if len(sys.argv) != 2:
    sys.exit(__doc__)
version = sys.argv[1]
if not re.fullmatch(r"\d+\.\d+\.\d+", version):
    sys.exit(f"Not a version like 1.2.3: {version}")
src = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..", "tradupress")
main = open(os.path.join(src, "tradu.php"), encoding="utf-8").read()
readme = open(os.path.join(src, "readme.txt"), encoding="utf-8").read()

def find(pattern, text):
    m = re.search(pattern, text, re.M)
    return m.group(1) if m else None

found = {
    "tradu.php, Version": find(r"^\s*\*\s*Version:\s*(\S+)", main),
    "tradu.php, TRADUPRESS_VERSION": find(r"define\( 'TRADUPRESS_VERSION', '([^']+)' \)", main),
    "readme.txt, Stable tag": find(r"^Stable tag:\s*(\S+)", readme),
}
wrong = [f"{place} is {value}" for place, value in found.items() if value != version]
if wrong:
    sys.exit(f"Not ready to release {version}: " + "; ".join(wrong))
changelog = re.split(r"^== ", readme.split("== Changelog ==", 1)[1], maxsplit=1, flags=re.M)[0]
entry = re.search(rf"^= {re.escape(version)} =\n(.*?)(?=^= |\Z)", changelog, re.M | re.S)
if not entry or not entry.group(1).strip():
    sys.exit(f"readme.txt has no changelog entry for {version}")
print(entry.group(1).strip())
