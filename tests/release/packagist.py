"""Register the repository once, then wait for the exact tag on Packagist's public CDN."""
from http.client import HTTPSConnection
import json
import os
import re
import time

NAME = "suyar/php-xid"
REPO = "https://github.com/suyar/php_xid"


def request(host, path, *, submit=False):
    # No cross-host redirects. The token never goes to the CDN or into a URL.
    headers = {"User-Agent": "suyar/php-xid release workflow", "Accept": "application/json"}
    body = None
    if submit:
        username, token = os.getenv("PACKAGIST_USERNAME"), os.getenv("PACKAGIST_TOKEN")
        if not username or not token:
            raise RuntimeError("Set PACKAGIST_USERNAME and PACKAGIST_TOKEN before publishing")
        headers.update({"Authorization": f"Bearer {username}:{token}", "Content-Type": "application/json"})
        body = json.dumps({"repository": REPO})
    conn = HTTPSConnection(host, timeout=30)
    try:
        conn.request("POST" if submit else "GET", path, body, headers)
        response = conn.getresponse()
        if not submit and response.status == 404:
            return None
        if not 200 <= response.status < 300:
            raise RuntimeError(f"{path} returned HTTP {response.status}")
        return json.load(response)
    finally:
        conn.close()


def indexed(tag, commit):
    data = request("repo.packagist.org", f"/p2/{NAME}.json")
    if not data:
        return False
    # Composer 2 metadata may store only fields changed since the previous version.
    package = {}
    for changes in data["packages"][NAME]:
        package.update(changes)
        if package["version"] == tag:
            source = package["source"]
            if (source["url"].removesuffix(".git") != REPO or source["reference"] != commit
                    or package["dist"]["reference"] != commit or package["type"] != "php-ext"):
                raise ValueError("Packagist repository, commit or package type mismatch")
            print(f"Verified {NAME} {tag} at {commit} on repo.packagist.org")
            return True
    return False


def publish(tag, commit):
    if not re.fullmatch(r"v\d+\.\d+\.\d+", tag) or not re.fullmatch("[a-f0-9]{40}", commit):
        raise ValueError("Expected a stable tag and full commit SHA")
    if indexed(tag, commit):
        return
    current = request("packagist.org", f"/packages/{NAME}.json")
    if current and current["package"]["repository"].removesuffix(".git") != REPO:
        raise ValueError("Packagist name belongs to another repository")
    action = "update" if current else "create"
    result = request("packagist.org", f"/api/{action}-package", submit=True)
    if result.get("status") != "success":
        raise RuntimeError(f"Packagist did not accept the {action} request")
    print(f"Packagist accepted {action} for {NAME}, waiting for public metadata")
    for _ in range(40):
        time.sleep(12)
        if indexed(tag, commit):
            return
    raise TimeoutError(f"Packagist did not index {tag} within the polling window")


if __name__ == "__main__":
    publish(os.environ["GITHUB_REF_NAME"], os.environ["GITHUB_SHA"])
