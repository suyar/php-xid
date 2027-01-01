"""Register the repository once, then wait for the exact tag on Packagist's public CDN."""
from http.client import HTTPSConnection
import json
import os
import re
import sys
import time

NAME = "suyar/php-xid"
REPO = "https://github.com/" + NAME
STUBS = "suyar/php-xid-stubs"
OLD_REPO = "https://github.com/suyar/php_xid"


def request(host, path, *, method="GET", repository=None):
    # No cross-host redirects. The token never goes to the CDN or into a URL.
    headers = {"User-Agent": "suyar/php-xid release workflow", "Accept": "application/json"}
    body = None
    if method != "GET":
        username, token = os.getenv("PACKAGIST_USERNAME"), os.getenv("PACKAGIST_TOKEN")
        if not username or not token:
            raise RuntimeError("Set PACKAGIST_USERNAME and PACKAGIST_TOKEN before publishing")
        headers.update({"Authorization": f"Bearer {username}:{token}", "Content-Type": "application/json"})
        body = json.dumps({"repository": repository})
    conn = HTTPSConnection(host, timeout=30)
    try:
        conn.request(method, path, body, headers)
        response = conn.getresponse()
        if method == "GET" and response.status == 404:
            return None
        if not 200 <= response.status < 300:
            raise RuntimeError(f"{path} returned HTTP {response.status}")
        return json.load(response)
    finally:
        conn.close()


def indexed(tag, commit, name=NAME):
    data = request("repo.packagist.org", f"/p2/{name}.json")
    if not data:
        return False
    # Composer 2 metadata may store only fields changed since the previous version.
    package = {}
    for changes in data["packages"][name]:
        package.update(changes)
        if package["version"] == tag:
            source = package["source"]
            package_type = "library" if name == STUBS else "php-ext"
            if (source["reference"] != commit or package["dist"]["reference"] != commit
                    or package["type"] != package_type):
                raise ValueError("Packagist commit or package type mismatch")
            url = source["url"].removesuffix(".git")
            if name == NAME and url == OLD_REPO:
                return False  # The CDN may still serve the old origin after the rename.
            if url != "https://github.com/" + name:
                raise ValueError("Packagist package source mismatch")
            print(f"Verified {name} {tag} at {commit} on repo.packagist.org")
            return True
    return False


def publish(tag, commit, name=NAME):
    if name not in (NAME, STUBS):
        raise ValueError("Unknown package")
    repo = "https://github.com/" + name
    if not re.fullmatch(r"v\d+\.\d+\.\d+", tag) or not re.fullmatch("[a-f0-9]{40}", commit):
        raise ValueError("Expected a stable tag and full commit SHA")
    if indexed(tag, commit, name):
        return
    current = request("packagist.org", f"/packages/{name}.json")
    if current:
        origin = current["package"]["repository"].removesuffix(".git")
        if name == NAME and origin == OLD_REPO:
            edited = request("packagist.org", f"/api/packages/{name}", method="PUT", repository=repo)
            if edited.get("status") != "success":
                raise RuntimeError("Packagist did not accept the repository rename")
        elif origin != repo:
            raise ValueError("Packagist name belongs to another repository")
    action = "update" if current else "create"
    result = request("packagist.org", f"/api/{action}-package", method="POST", repository=repo)
    if result.get("status") != "success":
        raise RuntimeError(f"Packagist did not accept the {action} request")
    print(f"Packagist accepted {action} for {name}, waiting for public metadata")
    for _ in range(40):
        time.sleep(12)
        if indexed(tag, commit, name):
            return
    raise TimeoutError(f"Packagist did not index {tag} within the polling window")


if __name__ == "__main__":
    publish(os.environ["GITHUB_REF_NAME"], os.environ["GITHUB_SHA"], *sys.argv[1:])
