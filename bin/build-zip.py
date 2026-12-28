"""Build the WordPress.org release zip: dist/tradu-<version>.zip (top folder: tradu/, the plugin slug).
Honours bin/distignore.txt (kept outside the plugin: Plugin Check forbids hidden files). Usage: python -I bin/build-zip.py"""
import fnmatch, os, re, sys, zipfile

ROOT = os.path.join(os.path.dirname(os.path.abspath(__file__)), "..")
SRC = os.path.join(ROOT, "tradupress")
main = open(os.path.join(SRC, "tradu.php"), encoding="utf-8").read()
version = re.search(r"^\s*\*\s*Version:\s*(\S+)", main, re.M).group(1)
stable = re.search(r"^Stable tag:\s*(\S+)", open(os.path.join(SRC, "readme.txt"), encoding="utf-8").read(), re.M).group(1)
if version != stable:
    sys.exit(f"Version mismatch: plugin header {version} vs readme Stable tag {stable}")

rules = [l.strip() for l in open(os.path.join(ROOT, "bin", "distignore.txt"), encoding="utf-8") if l.strip() and not l.startswith("#")]
def ignored(rel):
    parts = rel.split("/")
    return any(fnmatch.fnmatch(p, r) for r in rules for p in parts) or any(fnmatch.fnmatch(rel, r) for r in rules)

os.makedirs(os.path.join(ROOT, "dist"), exist_ok=True)
out = os.path.join(ROOT, "dist", f"tradu-{version}.zip")
n = 0
with zipfile.ZipFile(out, "w", zipfile.ZIP_DEFLATED) as z:
    for d, dirs, files in os.walk(SRC):
        rel_d = os.path.relpath(d, SRC).replace("\\", "/")
        dirs[:] = [x for x in dirs if not ignored((x if rel_d == "." else rel_d + "/" + x))]
        for f in files:
            rel = f if rel_d == "." else rel_d + "/" + f
            if ignored(rel):
                continue
            z.write(os.path.join(d, f), "tradu/" + rel)
            n += 1
print(f"{out}: {n} files")
