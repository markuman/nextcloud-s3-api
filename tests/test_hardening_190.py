import os
"""Fixes from the security review before 1.9.0: reads under a writer's lock,
writes that do not store what they were sent, the request's user, view-only
shares, password confirmation for keys, conditional deletes, version ids,
truncated chunked bodies, part names, empty folders in listings."""
import hashlib
import json
import secrets
import urllib.parse

import pytest
from conftest import Nextcloud
from s3client import NS, S3Client
from test_bucket import unshare
from test_integrity import small_quota  # noqa: F401  (fixture)


def file_id(nc, path):
    import re
    r = nc.http("PROPFIND", nc.dav_path(path),
                b'<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:oc="http://owncloud.org/ns">'
                b"<d:prop><oc:fileid/></d:prop></d:propfind>", {"Depth": "0"})
    return int(re.search(rb"<oc:fileid>(\d+)</oc:fileid>", r.body).group(1))


def storage_lock_key(sql, nc, path):
    """The `files/…` key Nextcloud's DB locking provider locks `path` under:
    md5 of `<storage id>::<internal path>`, see Common::acquireLock()."""
    fid = file_id(nc, path)
    row = sql("SELECT s.id AS sid, f.path FROM oc_filecache f JOIN oc_storages s ON s.numeric_id = f.storage "
              "WHERE f.fileid = ?", fid)[0]
    return "files/" + hashlib.md5(f"{row['sid']}::{row['path'].strip('/')}".encode()).hexdigest()


def hold_lock(sql, lock):
    """An exclusive lock, as a writer holds it. The provider leaves a row
    with lock 0 behind after every use, so replace whatever is there."""
    sql("DELETE FROM oc_file_locks WHERE `key` = ?", lock)
    sql("INSERT INTO oc_file_locks (`key`, `lock`, ttl) VALUES (?, -1, ?)", lock, 2**31 - 1)


def eventually(check, seconds=30):
    """The web server caches the app config per process (APCu), apart from
    occ: a change takes a moment to show."""
    import time
    deadline = time.monotonic() + seconds
    while True:
        result = check()
        if result or time.monotonic() > deadline:
            return result
        time.sleep(1)


# ---- 1. a GET while a writer holds the file -------------------------------------

def test_get_of_a_locked_file_is_slowdown_not_garbage(s3, nc, sql, env, bucket, prefix):
    """The file used to be opened after the headers were out: the lock
    error became Nextcloud's HTML error page as the body of a 200, with the
    object's Content-Length and ETag."""
    key = prefix + "ref"
    assert s3.put(bucket, key, b"refs/heads/main").status == 200
    lock = storage_lock_key(sql, nc, f"{env.main.folder}/{key}")
    hold_lock(sql, lock)
    try:
        r = s3.get(bucket, key)
        assert r.status == 503, (r.status, r.body[:200])
        assert r.error_code == "SlowDown"
        assert r.etag is None
    finally:
        sql("DELETE FROM oc_file_locks WHERE `key` = ?", lock)
    assert s3.get(bucket, key).body == b"refs/heads/main"


def test_head_of_a_locked_file_still_answers(s3, nc, sql, env, bucket, prefix):
    key = prefix + "ref"
    s3.put(bucket, key, b"abc")
    lock = storage_lock_key(sql, nc, f"{env.main.folder}/{key}")
    hold_lock(sql, lock)
    try:
        r = s3.head(bucket, key)
        assert r.status == 200
        assert r.header("content-length") == "3"
    finally:
        sql("DELETE FROM oc_file_locks WHERE `key` = ?", lock)


# ---- 2./3. what is stored is what was sent ----------------------------------------

def test_unreadable_object_has_no_fake_etag(s3, nc, sql, container, datadir, env, bucket, prefix):
    """A file shorter on the disk than in the file cache used to be hashed
    as far as it went, and the result served as its ETag for good."""
    key = prefix + "obj"
    s3.put(bucket, key, b"0123456789")
    fid = file_id(nc, f"{env.main.folder}/{key}")
    sql("DELETE FROM oc_s3api_etags WHERE file_id = ?", fid)
    path = f"{datadir}/{nc.user}/files/{env.main.folder}/{key}"
    container("sh", "-c", f"m=$(stat -c %Y '{path}') && printf 01234 > '{path}' && touch -d @$m '{path}'")
    r = s3.head(bucket, key)
    assert r.status == 500
    assert sql("SELECT etag FROM oc_s3api_etags WHERE file_id = ?", fid) == []


# ---- 4. the request's user --------------------------------------------------------

def test_versions_record_the_key_owner_as_author(s3, nc, env, bucket, prefix):
    key = prefix + "doc"
    s3.put(bucket, key, b"v1")
    s3.put(bucket, key, b"v2")
    r = nc.http("PROPFIND", f"/remote.php/dav/versions/{nc.user}/versions/{file_id(nc, f'{env.main.folder}/{key}')}",
                b'<?xml version="1.0"?><d:propfind xmlns:d="DAV:" xmlns:nc="http://nextcloud.org/ns">'
                b"<d:prop><nc:version-author/></d:prop></d:propfind>", {"Depth": "1"})
    assert r.status == 207, r.status
    assert f"<nc:version-author>{nc.user}</nc:version-author>".encode() in r.body, r.body


def test_app_restricted_to_groups_applies_to_s3(occ, make_user, env):
    """Up to 1.8 a group restriction switched the settings page off for
    everyone else, but their keys kept working."""
    user = make_user()
    folder = "data"
    user.mkcol(folder)
    b = user.create_bucket("/" + folder, f"grp-{secrets.token_hex(3)}")
    k = user.create_key(b["id"])
    client = S3Client(env.endpoint, k["accessKey"], k["secretKey"])
    assert client.put(b["bucketName"], "x", b"x").status == 200

    occ("app:enable", "s3_api", "--groups", "admin")
    try:
        assert eventually(lambda: client.get(b["bucketName"], "x").status == 403)
        assert client.get(b["bucketName"], "x").error_code == "AccessDenied"
    finally:
        occ("app:enable", "s3_api")
    assert eventually(lambda: client.get(b["bucketName"], "x").status == 200)


# ---- 5. view-only shares ----------------------------------------------------------

@pytest.fixture
def view_only_bucket(nc, nc_bob, env):
    """A bucket of the admin's on a folder Bob shared view-only (download
    switched off); yields (client, bucket name)."""
    folder = f"s3t-{env.run_id}-vo-{secrets.token_hex(2)}"
    nc_bob.mkcol(folder)
    nc_bob.upload(f"{folder}/obj", b"look, don't take")
    attrs = json.dumps([{"scope": "permissions", "key": "download", "value": False}])
    body = urllib.parse.urlencode({"path": "/" + folder, "shareType": "0", "shareWith": nc.user,
                                   "permissions": "31", "attributes": attrs}).encode()
    r = nc_bob.http("POST", "/ocs/v2.php/apps/files_sharing/api/v1/shares?format=json", body,
                    {"Content-Type": "application/x-www-form-urlencoded", "Accept": "application/json"})
    assert r.status == 200, r.body
    data = r.json()["ocs"]["data"]
    try:
        b = nc.create_bucket(data["file_target"], f"vo-{secrets.token_hex(3)}")
        k = nc.create_key(b["id"])
        yield S3Client(env.endpoint, k["accessKey"], k["secretKey"]), b["bucketName"]
    finally:
        unshare(nc_bob, data["id"])
        nc_bob.remove(folder)


def test_view_only_share_cannot_be_downloaded(view_only_bucket):
    client, bucket = view_only_bucket
    r = client.get(bucket, "obj")
    assert r.status == 403
    assert r.error_code == "AccessDenied"
    assert b"look" not in r.body
    # Metadata works, but no content hash becomes an oracle for guessed bytes.
    head = client.head(bucket, "obj")
    assert head.status == 200
    assert head.etag.endswith('-0"')
    listing = client.list_v2(bucket)
    etags = {c.findtext(f"{NS}Key"): c.findtext(f"{NS}ETag") for c in listing.xml().iter(f"{NS}Contents")}
    assert etags["obj"].endswith('-0"')
    content_md5 = f'"{hashlib.md5(b"look, don\'t take").hexdigest()}"'
    for candidate in [content_md5, '"0"']:
        assert client.head(bucket, "obj", headers={"If-Match": candidate}).status == 403
        assert client.delete(bucket, "obj", headers={"If-Match": candidate}).status == 403


def test_view_only_share_cannot_be_copied_out(view_only_bucket):
    client, bucket = view_only_bucket
    r = client.put(bucket, "copy", headers={"x-amz-copy-source": f"/{bucket}/obj"})
    assert r.status == 403
    r = client.request("POST", bucket, "mp", query={"uploads": ""})
    upload_id = r.xml().findtext(f"{NS}UploadId")
    r = client.request("PUT", bucket, "mp", query={"partNumber": "1", "uploadId": upload_id},
                       headers={"x-amz-copy-source": f"/{bucket}/obj"})
    assert r.status == 403
    r = client.put(bucket, "mp", b"own bytes", query={"partNumber": "2", "uploadId": upload_id})
    assert r.status == 200, r.body
    r = client.request("GET", bucket, "mp", query={"uploadId": upload_id})
    parts = {p.findtext(f"{NS}PartNumber"): p.findtext(f"{NS}ETag") for p in r.xml().iter(f"{NS}Part")}
    assert parts["2"].endswith('-0"')
    client.request("DELETE", bucket, "mp", query={"uploadId": upload_id})


# ---- 6. password confirmation for keys --------------------------------------------

class Browser:
    """A browser session against Nextcloud: cookies and request token."""

    def __init__(self, base_url, jar=None):
        import http.cookiejar
        import urllib.request
        self.base_url = base_url
        self.jar = jar if jar is not None else http.cookiejar.CookieJar()
        self.opener = urllib.request.build_opener(urllib.request.HTTPCookieProcessor(self.jar))
        self.token = None

    def request(self, method, path, body=None, headers=None):
        import urllib.error
        import urllib.request
        h = {"requesttoken": self.token or "", "Origin": self.base_url}
        h.update(headers or {})
        req = urllib.request.Request(self.base_url + path, data=body, method=method, headers=h)
        try:
            with self.opener.open(req) as resp:
                return resp.status, resp.read()
        except urllib.error.HTTPError as e:
            return e.code, e.read()

    def refresh_token(self):
        import re
        _, page = self.request("GET", "/settings/user")
        self.token = re.search(rb'data-requesttoken="([^"]+)"', page).group(1).decode()

    def login(self, user, password):
        import re
        _, page = self.request("GET", "/login")
        self.token = re.search(rb'data-requesttoken="([^"]+)"', page).group(1).decode()
        form = urllib.parse.urlencode({"user": user, "password": password, "requesttoken": self.token,
                                       "rememberme": "1", "timezone": "UTC", "timezone_offset": "0"}).encode()
        self.request("POST", "/login", form, {"Content-Type": "application/x-www-form-urlencoded"})
        self.refresh_token()

    def remembered(self):
        """A new session from the remember-me cookies alone: logged in, but
        no password typed in it."""
        import http.cookiejar
        jar = http.cookiejar.CookieJar()
        for c in self.jar:
            if c.name in ("nc_username", "nc_token", "nc_session_id"):
                jar.set_cookie(c)
        other = Browser(self.base_url, jar)
        other.refresh_token()
        return other


def test_key_creation_wants_a_confirmed_password_in_a_browser(base_url, make_user):
    user = make_user()
    user.mkcol("data")
    b = user.create_bucket("/data", f"pw-{secrets.token_hex(3)}")

    def create(browser):
        return browser.request("POST", f"/index.php/apps/s3_api/api/v1/buckets/{b['id']}/keys",
                               b'{"permission": "readonly"}', {"Content-Type": "application/json"})

    browser = Browser(base_url)
    browser.login(user.user, user.password)
    # Typing the password at the login counts as confirming it.
    assert create(browser)[0] == 201

    remembered = browser.remembered()
    status, body = create(remembered)
    assert status == 403, body
    assert b"Password confirmation is required" in body
    # Everything else still works in that session.
    assert remembered.request("GET", "/index.php/apps/s3_api/api/v1/buckets")[0] == 200

    status, _ = remembered.request("POST", "/login/confirm", urllib.parse.urlencode({"password": user.password}).encode(),
                                   {"Content-Type": "application/x-www-form-urlencoded"})
    assert status == 200
    assert create(remembered)[0] == 201


def test_key_creation_with_an_app_password_needs_no_confirmation(occ, make_user, base_url):
    user = make_user()
    user.mkcol("data")
    b = user.create_bucket("/data", f"ap-{secrets.token_hex(3)}")
    out = occ("user:auth-tokens:add", "--password-from-env", "--name=script", user.user,
              env={"NC_PASS": user.password})
    token = out.strip().splitlines()[-1].strip()
    via_app_password = Nextcloud(base_url, user.user, token)
    r = via_app_password.api("POST", f"/buckets/{b['id']}/keys", {"permission": "readonly"})
    assert r.status == 201, r.body


# ---- conditional delete, version ids ----------------------------------------------

def test_delete_with_if_match(s3, bucket, prefix):
    key = prefix + "obj"
    etag = s3.put(bucket, key, b"v1").etag
    r = s3.delete(bucket, key, headers={"If-Match": '"' + "0" * 32 + '"'})
    assert r.status == 412
    assert s3.get(bucket, key).body == b"v1"
    r = s3.delete(bucket, key, headers={"If-Match": etag})
    assert r.status == 204
    assert s3.get(bucket, key).status == 404
    r = s3.delete(bucket, key, headers={"If-Match": etag})
    assert r.status == 404
    assert r.error_code == "NoSuchKey"


def test_bulk_delete_with_etag(s3, bucket, prefix):
    a, b = prefix + "a", prefix + "b"
    etag_a = s3.put(bucket, a, b"a").etag
    s3.put(bucket, b, b"b")
    body = (f"<Delete><Object><Key>{a}</Key><ETag>{etag_a}</ETag></Object>"
            f"<Object><Key>{b}</Key><ETag>\"{'0' * 32}\"</ETag></Object></Delete>").encode()
    import base64
    r = s3.request("POST", bucket, body=body, query={"delete": ""},
                   headers={"Content-MD5": base64.b64encode(hashlib.md5(body).digest()).decode()})
    assert r.status == 200, r.body
    root = r.xml()
    assert [d.findtext(f"{NS}Key") for d in root.iter(f"{NS}Deleted")] == [a]
    errors = {e.findtext(f"{NS}Key"): e.findtext(f"{NS}Code") for e in root.iter(f"{NS}Error")}
    assert errors == {b: "PreconditionFailed"}
    assert s3.get(bucket, a).status == 404
    assert s3.get(bucket, b).body == b"b"


def test_bulk_delete_with_empty_etag_is_refused(s3, bucket, prefix):
    """Only an absent ETag makes a bulk delete unconditional."""
    import base64
    empty, whitespace, quoted, control = [prefix + name for name in ("empty", "whitespace", "quoted", "control")]
    for key in (empty, whitespace, quoted, control):
        assert s3.put(bucket, key, b"keep").status == 200
    body = (f"<Delete><Object><Key>{empty}</Key><ETag/></Object>"
            f"<Object><Key>{whitespace}</Key><ETag> \t </ETag></Object>"
            f"<Object><Key>{quoted}</Key><ETag>\"\"</ETag></Object>"
            f"<Object><Key>{control}</Key></Object></Delete>").encode()
    r = s3.request("POST", bucket, body=body, query={"delete": ""},
                   headers={"Content-MD5": base64.b64encode(hashlib.md5(body).digest()).decode()})
    assert r.status == 200, r.body
    root = r.xml()
    assert [d.findtext(f"{NS}Key") for d in root.iter(f"{NS}Deleted")] == [control]
    errors = {e.findtext(f"{NS}Key"): e.findtext(f"{NS}Code") for e in root.iter(f"{NS}Error")}
    assert errors == {empty: "InvalidArgument", whitespace: "InvalidArgument", quoted: "InvalidArgument"}
    for key in (empty, whitespace, quoted):
        assert s3.get(bucket, key).body == b"keep"
    assert s3.get(bucket, control).status == 404


@pytest.mark.parametrize("operation", ["get", "put", "delete"])
@pytest.mark.parametrize("value", ["", " \t "])
def test_empty_if_match_is_not_an_absent_condition(s3, bucket, prefix, operation, value):
    key = prefix + "obj"
    assert s3.put(bucket, key, b"keep").status == 200
    if operation == "get":
        r = s3.get(bucket, key, headers={"If-Match": value})
    elif operation == "put":
        r = s3.put(bucket, key, b"replace", headers={"If-Match": value})
    else:
        r = s3.delete(bucket, key, headers={"If-Match": value})
    assert r.status == 400, (operation, value, r.status, r.body)
    assert r.error_code == "InvalidArgument"
    assert s3.get(bucket, key).body == b"keep"


def test_empty_copy_source_condition_is_refused(s3, bucket, prefix):
    src, dst = prefix + "src", prefix + "dst"
    assert s3.put(bucket, src, b"source").status == 200
    r = s3.request("PUT", bucket, dst, headers={
        "x-amz-copy-source": f"/{bucket}/{src}", "x-amz-copy-source-if-match": " \t ",
    })
    assert r.status == 400, r.body
    assert r.error_code == "InvalidArgument"
    assert s3.get(bucket, dst).status == 404


def test_empty_complete_condition_is_refused(boto, s3, bucket, prefix):
    from test_multipart import complete_raw
    key = prefix + "mp"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    part = boto.upload_part(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=1, Body=b"x")["ETag"]
    r = complete_raw(s3, bucket, key, upload_id, [(1, part)], headers={"If-Match": ""})
    assert r.status == 400, r.body
    assert r.error_code == "InvalidArgument"
    assert s3.get(bucket, key).status == 404
    boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)


def test_version_id_other_than_null_is_refused(s3, bucket, prefix):
    key = prefix + "obj"
    s3.put(bucket, key, b"keep")
    r = s3.delete(bucket, key, query={"versionId": "3HL4kqtJlcpXroDTDmJ"})
    assert r.status == 400
    assert s3.get(bucket, key).body == b"keep"
    assert s3.get(bucket, key, query={"versionId": "null"}).body == b"keep"
    assert s3.delete(bucket, key, query={"versionId": "null"}).status == 204


def test_bulk_delete_with_version_id(s3, bucket, prefix):
    key = prefix + "obj"
    s3.put(bucket, key, b"keep")
    body = f"<Delete><Object><Key>{key}</Key><VersionId>abc</VersionId></Object></Delete>".encode()
    import base64
    r = s3.request("POST", bucket, body=body, query={"delete": ""},
                   headers={"Content-MD5": base64.b64encode(hashlib.md5(body).digest()).decode()})
    assert r.status == 200
    assert next(r.xml().iter(f"{NS}Error")).findtext(f"{NS}Code") == "NoSuchVersion"
    assert s3.get(bucket, key).body == b"keep"


# ---- aws-chunked without terminator and length ------------------------------------

def test_unsigned_chunked_body_cut_off_without_length_is_refused(s3, bucket, prefix):
    body = b"6\r\nhello \r\n5\r\nworld\r\n"
    r = s3.request("PUT", bucket, prefix + "obj", body, payload_hash="STREAMING-UNSIGNED-PAYLOAD-TRAILER",
                   headers={"Content-Encoding": "aws-chunked"})
    assert r.status == 400
    assert r.error_code == "IncompleteBody"
    assert s3.get(bucket, prefix + "obj").status == 404


def test_unsigned_chunked_body_without_terminator_but_with_length_still_works(s3, bucket, prefix):
    r = s3.put_chunked_unsigned(bucket, prefix + "obj", [b"hello ", b"world"], final=False)
    assert r.status == 200, r.body
    assert s3.get(bucket, prefix + "obj").body == b"hello world"


# ---- part names, part integrity ---------------------------------------------------

def test_conflict_copy_of_a_part_is_not_a_part(boto, s3, nc, container, datadir, env, bucket, prefix):
    key = prefix + "mp"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    etag = boto.upload_part(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=1, Body=b"real")["ETag"]
    scratch = f"{datadir}/{nc.user}/files/{env.main.folder}/.s3-uploads/{upload_id}"
    container("sh", "-c", f"cp '{scratch}/00001' '{scratch}/00001 (2)' && cp '{scratch}/00001' '{scratch}/1'")
    container("php", "occ", "files:scan", "--path", f"{nc.user}/files/{env.main.folder}/.s3-uploads", "-q")
    parts = boto.list_parts(Bucket=bucket, Key=key, UploadId=upload_id)["Parts"]
    assert [(p["PartNumber"], p["ETag"]) for p in parts] == [(1, etag)]
    boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)


def test_part_changed_on_disk_is_refused_at_completion(boto, s3, nc, container, datadir, env, bucket, prefix):
    from test_multipart import complete_raw
    key = prefix + "mp"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    etag = boto.upload_part(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=1, Body=b"aaaa")["ETag"]
    part = f"{datadir}/{nc.user}/files/{env.main.folder}/.s3-uploads/{upload_id}/00001"
    # Same size and mtime: the recorded ETag still counts as current.
    container("sh", "-c", f"m=$(stat -c %Y '{part}') && printf bbbb > '{part}' && touch -d @$m '{part}'")
    r = complete_raw(s3, bucket, key, upload_id, [(1, etag)])
    assert r.status == 400, r.body
    assert r.error_code == "InvalidPart"
    assert s3.get(bucket, key).status == 404
    boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)


# ---- listing ----------------------------------------------------------------------

def test_empty_folder_is_no_common_prefix(s3, nc, env, bucket, prefix):
    s3.put(bucket, prefix + "full/x", b"x")
    nc.mkdirs(f"{env.main.folder}/{prefix}empty/nested")
    r = s3.list_v2(bucket, prefix=prefix, delimiter="/")
    prefixes = [p.findtext(f"{NS}Prefix") for p in r.xml().iter(f"{NS}CommonPrefixes")]
    assert prefixes == [prefix + "full/"]


def test_max_keys_zero_returns_an_empty_page(s3, bucket, prefix):
    assert s3.put(bucket, prefix + "a", b"a").status == 200
    assert s3.put(bucket, prefix + "dir/b", b"b").status == 200
    responses = [
        s3.request("GET", bucket, query={"prefix": prefix, "delimiter": "/", "max-keys": "0"}),
        s3.list_v2(bucket, prefix=prefix, delimiter="/", max_keys=0),
    ]
    for r in responses:
        assert r.status == 200, r.body
        root = r.xml()
        assert root.findtext(f"{NS}MaxKeys") == "0"
        assert root.findtext(f"{NS}IsTruncated") == "false"
        assert list(root.iter(f"{NS}Contents")) == []
        assert list(root.iter(f"{NS}CommonPrefixes")) == []
        assert root.find(f"{NS}NextMarker") is None
        assert root.find(f"{NS}NextContinuationToken") is None


def test_failed_precondition_creates_no_parent_folders(s3, nc, env, bucket, prefix):
    key = prefix + "missing/nested/obj"
    r = s3.put(bucket, key, b"x", headers={"If-Match": '"does-not-exist"'})
    assert r.status == 412, r.body
    assert not nc.exists(f"{env.main.folder}/{prefix}missing")
    assert s3.get(bucket, key).status == 404


def test_locked_file_does_not_break_a_listing(s3, nc, sql, env, bucket, prefix):
    key = prefix + "locked"
    s3.put(bucket, prefix + "a", b"a")
    s3.put(bucket, key, b"locked")
    sql("DELETE FROM oc_s3api_etags WHERE file_id = ?", file_id(nc, f"{env.main.folder}/{key}"))
    lock = storage_lock_key(sql, nc, f"{env.main.folder}/{key}")
    hold_lock(sql, lock)
    try:
        r = s3.list_v2(bucket, prefix=prefix)
        assert r.status == 200, r.body
        etags = {c.findtext(f"{NS}Key"): c.findtext(f"{NS}ETag") for c in r.xml().iter(f"{NS}Contents")}
        assert etags[key].endswith('-0"')
        assert etags[prefix + "a"] == f'"{hashlib.md5(b"a").hexdigest()}"'
    finally:
        sql("DELETE FROM oc_file_locks WHERE `key` = ?", lock)


# ---- second review: races between writers, deep prefixes, copy sources -----------

def test_deep_keys_still_roll_up_into_prefixes(s3, nc, env, bucket, prefix):
    s3.put(bucket, prefix + "a/b/c/d/obj", b"x")
    s3.put(bucket, prefix + "top", b"x")
    nc.mkdirs(f"{env.main.folder}/{prefix}e/f/g")
    r = s3.list_v2(bucket, prefix=prefix, delimiter="/")
    prefixes = [p.findtext(f"{NS}Prefix") for p in r.xml().iter(f"{NS}CommonPrefixes")]
    assert prefixes == [prefix + "a/"]
    r = s3.list_v2(bucket, prefix=prefix + "a/b/", delimiter="/")
    assert [p.findtext(f"{NS}Prefix") for p in r.xml().iter(f"{NS}CommonPrefixes")] == [prefix + "a/b/c/"]


def test_concurrent_unconditional_puts_never_lose_a_confirmed_write(env, bucket, prefix):
    """Writers of different sizes on one key, without a key lock: each gets
    200, or 500/503 when its check read another's bytes or Nextcloud's file
    lock was taken -- never a wrong 200, and nothing is deleted, so the key
    ends up holding a body that was confirmed.

    A regression guard, no proof: the windows are too narrow to hit from
    outside on purpose."""
    from concurrent.futures import ThreadPoolExecutor
    key = prefix + "race"
    bodies = [bytes([65 + i]) * (1_000_000 + i * 300_000) for i in range(12)]

    def put(body):
        client = env.client(env.rw)
        return client.put(bucket, key, body).status

    for _ in range(5):
        with ThreadPoolExecutor(len(bodies)) as pool:
            statuses = list(pool.map(put, bodies))
        assert set(statuses) <= {200, 500, 503}, statuses
        if 200 not in statuses:
            continue
        client = env.client(env.rw)
        got = client.get(bucket, key)
        assert got.status == 200
        assert got.body in [b for b, s in zip(bodies, statuses) if s == 200]
        assert got.etag.strip('"') == hashlib.md5(got.body).hexdigest()


def test_concurrent_parts_with_one_number_never_lose_a_confirmed_part(boto, env, bucket, prefix):
    from concurrent.futures import ThreadPoolExecutor
    key = prefix + "mp"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    bodies = [bytes([65 + i]) * (100_000 + i * 30_000) for i in range(6)]

    def put(body):
        # 503 is Nextcloud's file lock on the part folder, retryable: retried
        # as an SDK would.
        client = env.client(env.rw)
        for _ in range(5):
            status = client.request("PUT", bucket, key, body, query={"uploadId": upload_id, "partNumber": "1"}).status
            if status != 503:
                return status
        return status

    with ThreadPoolExecutor(len(bodies)) as pool:
        statuses = list(pool.map(put, bodies))
    assert set(statuses) <= {200, 503}, statuses
    assert 200 in statuses
    parts = boto.list_parts(Bucket=bucket, Key=key, UploadId=upload_id)["Parts"]
    assert len(parts) == 1
    out = boto.complete_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id,
                                         MultipartUpload={"Parts": [{"PartNumber": 1, "ETag": parts[0]["ETag"]}]})
    body = boto.get_object(Bucket=bucket, Key=key)["Body"].read()
    assert body in [b for b, s in zip(bodies, statuses) if s == 200]
    assert out["ETag"].endswith('-1"')


def test_unsigned_chunked_body_cut_off_with_only_a_trailer_name_is_refused(s3, bucket, prefix):
    body = b"6\r\nhello \r\n5\r\nworld\r\n"
    r = s3.request("PUT", bucket, prefix + "obj", body, payload_hash="STREAMING-UNSIGNED-PAYLOAD-TRAILER",
                   headers={"Content-Encoding": "aws-chunked", "x-amz-trailer": "x-foo"})
    assert r.status == 400
    assert r.error_code == "IncompleteBody"
    assert s3.get(bucket, prefix + "obj").status == 404


def test_copy_source_version_other_than_null_is_refused(boto, s3, bucket, prefix):
    src, dst = prefix + "src", prefix + "dst"
    s3.put(bucket, src, b"source")
    s3.put(bucket, dst, b"target")
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}?versionId=abc"})
    assert r.status == 400
    assert s3.get(bucket, dst).body == b"target"
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}?versionId=null"})
    assert r.status == 200, r.body
    assert s3.get(bucket, dst).body == b"source"

    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=prefix + "mp")["UploadId"]
    r = s3.request("PUT", bucket, prefix + "mp", query={"uploadId": upload_id, "partNumber": "1"},
                   headers={"x-amz-copy-source": f"/{bucket}/{src}?versionId=abc"})
    assert r.status == 400
    assert boto.list_parts(Bucket=bucket, Key=prefix + "mp", UploadId=upload_id).get("Parts", []) == []
    boto.abort_multipart_upload(Bucket=bucket, Key=prefix + "mp", UploadId=upload_id)


def test_copy_of_a_multipart_source_is_checked_and_kept(boto, s3, bucket, prefix):
    src, dst = prefix + "src", prefix + "dst"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=src)["UploadId"]
    part = boto.upload_part(Bucket=bucket, Key=src, UploadId=upload_id, PartNumber=1, Body=b"multi")
    boto.complete_multipart_upload(Bucket=bucket, Key=src, UploadId=upload_id,
                                   MultipartUpload={"Parts": [{"PartNumber": 1, "ETag": part["ETag"]}]})
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}"})
    assert r.status == 200, r.body
    got = s3.get(bucket, dst)
    assert got.body == b"multi"
    assert got.etag == f'"{hashlib.md5(b"multi").hexdigest()}"'


def test_copy_from_a_source_with_a_stale_plain_etag_works(s3, sql, nc, env, bucket, prefix):
    """An ETag recorded by an older version that is 32 hex characters but not
    the content's MD5 must not make a correct copy fail."""
    src, dst = prefix + "src", prefix + "dst"
    s3.put(bucket, src, b"source")
    sql("UPDATE oc_s3api_etags SET etag = ? WHERE file_id = ?", "f" * 32, file_id(nc, f"{env.main.folder}/{src}"))
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}"})
    assert r.status == 200, r.body
    assert s3.get(bucket, dst).body == b"source"


@pytest.mark.parametrize("header", ["x-amz-server-side-encryption-customer-algorithm", "x-amz-object-lock-mode",
                                    "x-amz-object-lock-legal-hold"])
def test_guarantees_we_cannot_give_are_refused(s3, bucket, prefix, header):
    r = s3.put(bucket, prefix + "obj", b"x", headers={header: "AES256"})
    assert r.status == 501
    assert r.error_code == "NotImplemented"
    assert s3.get(bucket, prefix + "obj").status == 404


# ---- third review: nothing deleted on a failed check, copies, guarantees ---------

def test_copy_over_quota_leaves_the_target_alone(small_quota):
    """Nextcloud's quota stream cut such a copy short, and the check after
    it removed the target -- an overwrite lost the old object for nothing.
    Now it is refused before anything is written."""
    client, bucket = small_quota
    assert client.put(bucket, "big", b"x" * (600 * 1024)).status == 200
    assert client.put(bucket, "target", b"keep").status == 200
    r = client.request("PUT", bucket, "target", headers={"x-amz-copy-source": f"/{bucket}/big"})
    assert r.status == 403, r.body
    assert r.error_code == "AccessDenied"
    assert client.get(bucket, "target").body == b"keep"


def test_failed_check_leaves_the_object_and_an_honest_etag(s3, nc, sql, container, datadir, env, bucket, prefix):
    """A size check that fails -- here: a file shrunk on the disk under the
    key between the write and its read-back is too narrow to provoke, so a
    copy from a source that is shorter on the disk than in the file cache --
    no longer deletes anything, and records no ETag the content does not
    have."""
    src, dst = prefix + "src", prefix + "dst"
    s3.put(bucket, src, b"0123456789")
    s3.put(bucket, dst, b"keep")
    path = f"{datadir}/{nc.user}/files/{env.main.folder}/{src}"
    container("sh", "-c", f"m=$(stat -c %Y '{path}') && printf 01234 > '{path}' && touch -d @$m '{path}'")
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}"})
    assert r.status == 500, r.body
    got = s3.get(bucket, dst)
    assert got.status == 200
    assert got.etag.strip('"') == hashlib.md5(got.body).hexdigest()
    assert not [p for p in nc.trash() if p.endswith(dst)]


@pytest.mark.parametrize("header,value", [
    ("x-amz-server-side-encryption", "aws:kms"),
    ("x-amz-server-side-encryption-aws-kms-key-id", "k"),
    ("x-amz-server-side-encryption-bucket-key-enabled", "true"),
    ("x-amz-object-lock-event-hold", "ON"),
])
def test_more_guarantees_are_refused(s3, bucket, prefix, header, value):
    r = s3.put(bucket, prefix + "obj", b"x", headers={header: value})
    assert r.status == 501
    assert s3.get(bucket, prefix + "obj").status == 404


def test_sse_s3_is_still_accepted(s3, bucket, prefix):
    """The Terraform/OpenTofu S3 backend sends it with `encrypt = true`."""
    assert s3.put(bucket, prefix + "obj", b"x", headers={"x-amz-server-side-encryption": "AES256"}).status == 200


@pytest.mark.parametrize("header", ["x-amz-if-match-size", "x-amz-if-match-last-modified-time"])
def test_conditional_delete_we_cannot_evaluate_is_refused(s3, bucket, prefix, header):
    key = prefix + "obj"
    s3.put(bucket, key, b"keep")
    r = s3.delete(bucket, key, headers={header: "1"})
    assert r.status == 501
    assert s3.get(bucket, key).body == b"keep"


def test_chunked_body_cut_inside_the_final_line_is_refused(s3, bucket, prefix):
    body = b"5\r\nhello\r\n0"
    r = s3.request("PUT", bucket, prefix + "obj", body, payload_hash="STREAMING-UNSIGNED-PAYLOAD-TRAILER",
                   headers={"Content-Encoding": "aws-chunked", "x-amz-decoded-content-length": "5"})
    assert r.status == 400
    assert r.error_code == "IncompleteBody"


def test_get_honours_modified_since(s3, bucket, prefix):
    key = prefix + "obj"
    s3.put(bucket, key, b"x")
    past, future = "Mon, 01 Jan 2001 00:00:00 GMT", "Fri, 01 Jan 2100 00:00:00 GMT"
    assert s3.get(bucket, key, headers={"If-Modified-Since": future}).status == 304
    assert s3.get(bucket, key, headers={"If-Modified-Since": past}).status == 200
    assert s3.get(bucket, key, headers={"If-Unmodified-Since": past}).status == 412
    assert s3.get(bucket, key, headers={"If-Unmodified-Since": future}).status == 200
    assert s3.head(bucket, key, headers={"If-Modified-Since": future}).status == 304


def test_continuation_after_a_prefix_skips_it(s3, nc, env, bucket, prefix):
    for name in ("a", "b", "c"):
        s3.put(bucket, f"{prefix}{name}/x", b"x")
    r = s3.list_v2(bucket, prefix=prefix, delimiter="/", max_keys=1)
    first = [p.findtext(f"{NS}Prefix") for p in r.xml().iter(f"{NS}CommonPrefixes")]
    assert first == [prefix + "a/"]
    token = r.xml().findtext(f"{NS}NextContinuationToken")
    r = s3.list_v2(bucket, prefix=prefix, delimiter="/", continuation_token=token)
    assert [p.findtext(f"{NS}Prefix") for p in r.xml().iter(f"{NS}CommonPrefixes")] == [prefix + "b/", prefix + "c/"]


# ---- fourth review: key locks, failed-write ETags, fences -------------------------

def test_unconditional_writes_share_the_key_lock(s3, sql, env, bucket, prefix):
    """Every writer is serialised through read-back and the ETag commit;
    unconditional deletes still take no key lock."""
    from test_cleanup import lock_key
    import time
    key = prefix + "obj"
    lk = lock_key(sql, env, key)
    sql("INSERT INTO oc_s3api_locks (lock_key, acquired_at) VALUES (?, ?)", lk, int(time.time()))
    try:
        assert s3.put(bucket, key, b"x").status == 503
        assert s3.delete(bucket, key).status == 204
        assert s3.put(bucket, key, b"y", headers={"If-None-Match": "*"}).status == 503
    finally:
        sql("DELETE FROM oc_s3api_locks WHERE lock_key = ?", lk)


def test_failed_create_only_write_never_deletes_the_current_file(s3, nc, sql, container, datadir, env, bucket, prefix):
    """A failed create leaves whatever bytes are current and an honest ETag.
    Automatic deletion could remove a later, already confirmed write instead.
    Provoked with a copy from a source shorter on disk than in the file cache."""
    src, dst = prefix + "src", prefix + "ref"
    s3.put(bucket, src, b"0123456789")
    path = f"{datadir}/{nc.user}/files/{env.main.folder}/{src}"
    container("sh", "-c", f"m=$(stat -c %Y '{path}') && printf 01234 > '{path}' && touch -d @$m '{path}'")
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}", "If-None-Match": "*"})
    assert r.status == 500, r.body
    got = s3.get(bucket, dst)
    assert got.status == 200
    assert got.etag.strip('"') == hashlib.md5(got.body).hexdigest()
    assert s3.put(bucket, dst, b"retry", headers={"If-Match": got.etag}).status == 200


def test_failed_overwrite_keeps_no_stale_etag(s3, nc, sql, container, datadir, env, bucket, prefix):
    """Old target and torso of the same length: the old ETag must not stay
    current for the new bytes."""
    src, dst = prefix + "src", prefix + "dst"
    s3.put(bucket, src, b"ABCDEFGHIJ")
    old = s3.put(bucket, dst, b"01234").etag
    path = f"{datadir}/{nc.user}/files/{env.main.folder}/{src}"
    container("sh", "-c", f"m=$(stat -c %Y '{path}') && printf ABCDE > '{path}' && touch -d @$m '{path}'")
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}"})
    assert r.status == 500, r.body
    got = s3.get(bucket, dst)
    assert got.status == 200
    assert got.etag.strip('"') == hashlib.md5(got.body).hexdigest()
    if got.body != b"01234":
        assert got.etag != old


def test_self_copy_with_a_full_quota_works(small_quota):
    client, bucket = small_quota
    assert client.put(bucket, "big", b"x" * (900 * 1024)).status == 200
    r = client.request("PUT", bucket, "big", headers={"x-amz-copy-source": f"/{bucket}/big",
                                                       "x-amz-metadata-directive": "REPLACE"})
    assert r.status == 200, r.body


def test_overwrite_that_does_not_fit_leaves_the_object(small_quota):
    """Nextcloud does not count the content an overwrite replaces against the
    quota (WebDAV neither): refused up front, the old object stays."""
    client, bucket = small_quota
    assert client.put(bucket, "big", b"x" * (700 * 1024)).status == 200
    r = client.put(bucket, "big", b"y" * (700 * 1024))
    assert r.status == 403
    assert client.get(bucket, "big").body == b"x" * (700 * 1024)


def test_bulk_delete_with_size_condition_is_refused(s3, bucket, prefix):
    import base64
    key = prefix + "obj"
    s3.put(bucket, key, b"keep")
    body = f"<Delete><Object><Key>{key}</Key><Size>999</Size></Object></Delete>".encode()
    r = s3.request("POST", bucket, body=body, query={"delete": ""},
                   headers={"Content-MD5": base64.b64encode(hashlib.md5(body).digest()).decode()})
    assert r.status == 200
    assert next(r.xml().iter(f"{NS}Error")).findtext(f"{NS}Code") == "NotImplemented"
    assert s3.get(bucket, key).body == b"keep"


@pytest.mark.parametrize("etag", ["", '""'])
def test_complete_wants_part_etags(boto, s3, bucket, prefix, etag):
    from test_multipart import complete_raw
    key = prefix + "mp"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    boto.upload_part(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=1, Body=b"x")
    r = complete_raw(s3, bucket, key, upload_id, [(1, etag)])
    assert r.status == 400
    assert s3.get(bucket, key).status == 404
    boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)


def test_failed_part_replacement_keeps_the_earlier_part(boto, s3, bucket, prefix):
    """A part sent again that fails (here: its Content-MD5 does not match,
    refused before it is stored -- the closest one gets from outside) leaves
    the earlier upload of that part usable."""
    import base64
    key = prefix + "mp"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    first = boto.upload_part(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=1, Body=b"first")["ETag"]
    r = s3.request("PUT", bucket, key, b"second", query={"uploadId": upload_id, "partNumber": "1"},
                   headers={"Content-MD5": base64.b64encode(hashlib.md5(b"other").digest()).decode()})
    assert r.status == 400
    out = boto.complete_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id,
                                         MultipartUpload={"Parts": [{"PartNumber": 1, "ETag": first}]})
    assert boto.get_object(Bucket=bucket, Key=key)["Body"].read() == b"first"
    assert out["ETag"].endswith('-1"')


def test_part_with_a_short_source_keeps_the_earlier_part(boto, s3, nc, container, datadir, env, bucket, prefix):
    """UploadPartCopy from a source shorter on the disk than in the file
    cache: the new part fails its size check and is dropped, the earlier
    one stays."""
    key, src = prefix + "mp", prefix + "src"
    s3.put(bucket, src, b"0123456789")
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    first = boto.upload_part(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=1, Body=b"first")["ETag"]
    path = f"{datadir}/{nc.user}/files/{env.main.folder}/{src}"
    container("sh", "-c", f"m=$(stat -c %Y '{path}') && printf 01234 > '{path}' && touch -d @$m '{path}'")
    r = s3.request("PUT", bucket, key, query={"uploadId": upload_id, "partNumber": "1"},
                   headers={"x-amz-copy-source": f"/{bucket}/{src}"})
    assert r.status == 500, r.body
    parts = boto.list_parts(Bucket=bucket, Key=key, UploadId=upload_id)["Parts"]
    assert [(p["PartNumber"], p["ETag"]) for p in parts] == [(1, first)]
    boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)


def test_chunk_without_its_terminator_is_refused(s3, bucket, prefix):
    body = b"5\r\nhello"
    r = s3.request("PUT", bucket, prefix + "obj", body, payload_hash="STREAMING-UNSIGNED-PAYLOAD-TRAILER",
                   headers={"Content-Encoding": "aws-chunked", "x-amz-decoded-content-length": "5"})
    assert r.status == 400
    assert r.error_code == "IncompleteBody"


def test_relative_dates_are_ignored(s3, bucket, prefix):
    key = prefix + "obj"
    s3.put(bucket, key, b"x")
    assert s3.get(bucket, key, headers={"If-Modified-Since": "tomorrow"}).status == 200
    assert s3.get(bucket, key, headers={"If-Unmodified-Since": "2001-01-01"}).status == 200


def test_list_parts_page_hashes_only_its_parts(boto, s3, sql, nc, env, bucket, prefix):
    key = prefix + "mp"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    for n in (1, 2, 3):
        boto.upload_part(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=n, Body=bytes([48 + n]))
    folder = f"{env.main.folder}/.s3-uploads/{upload_id}"
    ids = [file_id(nc, f"{folder}/0000{n}") for n in (1, 2, 3)]
    sql("DELETE FROM oc_s3api_etags WHERE file_id IN (?, ?, ?)", *ids)
    page = boto.list_parts(Bucket=bucket, Key=key, UploadId=upload_id, MaxParts=1)
    assert [p["PartNumber"] for p in page["Parts"]] == [1]
    hashed = sql("SELECT file_id FROM oc_s3api_etags WHERE file_id IN (?, ?, ?)", *ids)
    assert [r["file_id"] for r in hashed] == [ids[0]]
    boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)


def test_failed_if_match_overwrite_leaves_the_torso(s3, nc, container, datadir, env, bucket, prefix):
    """The documented hard case for compare-and-swap clients: an If-Match
    overwrite that fails its check is not undone. The key holds the torso
    under its own, honest ETag; the client's retry with the old ETag gets
    412."""
    src, dst = prefix + "src", prefix + "ref"
    s3.put(bucket, src, b"0123456789")
    old = s3.put(bucket, dst, b"old-value").etag
    path = f"{datadir}/{nc.user}/files/{env.main.folder}/{src}"
    container("sh", "-c", f"m=$(stat -c %Y '{path}') && printf 01234 > '{path}' && touch -d @$m '{path}'")
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}", "If-Match": old})
    assert r.status == 500, r.body
    got = s3.get(bucket, dst)
    assert got.status == 200
    assert got.etag != old
    assert got.etag.strip('"') == hashlib.md5(got.body).hexdigest()
    assert s3.put(bucket, dst, b"retry", headers={"If-Match": old}).status == 412


# ---- fifth review ----------------------------------------------------------------

def test_start_after_inside_a_prefix_without_later_keys(s3, bucket, prefix):
    s3.put(bucket, prefix + "a/a", b"x")
    s3.put(bucket, prefix + "b/a", b"x")
    for query in ({"start_after": prefix + "a/z"}, {"marker": prefix + "a/z"}):
        if "marker" in query:
            r = s3.request("GET", bucket, query={"prefix": prefix, "delimiter": "/", "marker": query["marker"]})
        else:
            r = s3.list_v2(bucket, prefix=prefix, delimiter="/", **query)
        assert [p.findtext(f"{NS}Prefix") for p in r.xml().iter(f"{NS}CommonPrefixes")] == [prefix + "b/"], query
    r = s3.list_v2(bucket, prefix=prefix, delimiter="/", start_after=prefix + "a/0")
    assert [p.findtext(f"{NS}Prefix") for p in r.xml().iter(f"{NS}CommonPrefixes")] == [prefix + "a/", prefix + "b/"]


def test_chunked_body_without_the_blank_line_after_trailers_is_refused(s3, bucket, prefix):
    body = b"5\r\nhello\r\n0\r\n"
    r = s3.request("PUT", bucket, prefix + "obj", body, payload_hash="STREAMING-UNSIGNED-PAYLOAD-TRAILER",
                   headers={"Content-Encoding": "aws-chunked", "x-amz-decoded-content-length": "5"})
    assert r.status == 400
    assert r.error_code == "IncompleteBody"


def test_chunk_terminator_must_end_in_lf(s3, bucket, prefix):
    body = b"5\r\nhello\r\r0\r\n\r\n"
    r = s3.request("PUT", bucket, prefix + "obj", body, payload_hash="STREAMING-UNSIGNED-PAYLOAD-TRAILER",
                   headers={"Content-Encoding": "aws-chunked", "x-amz-decoded-content-length": "5"})
    assert r.status == 400
    assert s3.get(bucket, prefix + "obj").status == 404


def test_marker_inside_a_prefix_looks_into_subfolders(s3, bucket, prefix):
    s3.put(bucket, prefix + "a/a", b"x")
    s3.put(bucket, prefix + "a/m/k", b"x")
    names = lambda r: [p.findtext(f"{NS}Prefix") for p in r.xml().iter(f"{NS}CommonPrefixes")]
    assert names(s3.list_v2(bucket, prefix=prefix, delimiter="/", start_after=prefix + "a/b")) == [prefix + "a/"]
    assert names(s3.list_v2(bucket, prefix=prefix, delimiter="/", start_after=prefix + "a/m/k")) == []
    assert names(s3.list_v2(bucket, prefix=prefix, delimiter="/", start_after=prefix + "a/m/")) == [prefix + "a/"]


def test_reader_hash_replaces_only_the_record_it_saw(s3, bucket, prefix, sql):
    """A reader records its hash only over the record it read before
    hashing. A stale record is replaced in place, exactly once."""
    key = prefix + "obj-" + os.urandom(3).hex()
    etag = s3.put(bucket, key, b"abc").header("ETag").strip('"')
    (row,) = sql("SELECT e.file_id FROM oc_s3api_etags e JOIN oc_filecache f ON f.fileid = e.file_id "
                 "WHERE e.etag = ? AND f.path LIKE ?", etag, "%/" + key)
    sql("UPDATE oc_s3api_etags SET file_mtime = file_mtime - 100 WHERE file_id = ?", row["file_id"])
    assert s3.head(bucket, key).header("ETag").strip('"') == etag
    rows = sql("SELECT file_mtime FROM oc_s3api_etags WHERE file_id = ?", row["file_id"])
    assert len(rows) == 1
    assert s3.head(bucket, key).header("ETag").strip('"') == etag


def test_record_without_a_generation_is_kept_until_it_changes(s3, bucket, prefix, sql):
    """A row from before the generation column (NULL) is still served as it
    is, and a read leaves its legacy NULL generation intact."""
    key = prefix + "old-" + os.urandom(3).hex()
    etag = s3.put(bucket, key, b"old").header("ETag").strip('"')
    (row,) = sql("SELECT e.file_id FROM oc_s3api_etags e JOIN oc_filecache f ON f.fileid = e.file_id "
                 "WHERE e.etag = ? AND f.path LIKE ?", etag, "%/" + key)
    sql("UPDATE oc_s3api_etags SET guard = NULL WHERE file_id = ?", row["file_id"])
    assert s3.head(bucket, key).header("ETag").strip('"') == etag
    assert sql("SELECT guard FROM oc_s3api_etags WHERE file_id = ?", row["file_id"])[0]["guard"] is None


def test_a_write_rotates_the_generation(s3, bucket, prefix, sql):
    key = prefix + "gen-" + os.urandom(3).hex()
    s3.put(bucket, key, b"one")
    (row,) = sql("SELECT e.file_id, e.guard FROM oc_s3api_etags e JOIN oc_filecache f ON f.fileid = e.file_id "
                 "WHERE f.path LIKE ?", "%/" + key)
    assert row["guard"]
    s3.put(bucket, key, b"two")
    (again,) = sql("SELECT guard FROM oc_s3api_etags WHERE file_id = ?", row["file_id"])
    assert again["guard"] and again["guard"] != row["guard"]


# ---- fifth review: lock names across mounts and case, view-only ETags -------------

def test_key_lock_is_case_insensitive(s3, sql, env, bucket, prefix):
    """On a case-insensitive storage `A` and `a` are one file: one lock."""
    from test_cleanup import lock_key
    import time
    lk = lock_key(sql, env, prefix + "Obj")
    sql("INSERT INTO oc_s3api_locks (lock_key, acquired_at) VALUES (?, ?)", lk, int(time.time()))
    try:
        assert s3.put(bucket, prefix + "obj", b"x", headers={"If-None-Match": "*"}).status == 503
    finally:
        sql("DELETE FROM oc_s3api_locks WHERE lock_key = ?", lk)


def test_key_lock_follows_a_mount_inside_the_bucket(nc_bob, sql, env, make_user):
    """Bob's bucket on Proj, shared with Alice, whose bucket is her whole
    home: Bob's `x` and Alice's `Proj/x` are one file and one lock."""
    from conftest import object_lock_key
    from test_bucket import share_with
    import time
    alice = make_user()
    folder = f"s3t-{env.run_id}-mnt-{secrets.token_hex(2)}"
    nc_bob.mkcol(folder)
    nc_bob.upload(f"{folder}/x", b"bob's")
    nc_bob.create_bucket("/" + folder, f"mnt-{secrets.token_hex(3)}")
    share_id, target = share_with(nc_bob, folder, alice)
    try:
        b = alice.create_bucket("/", f"home-{secrets.token_hex(3)}")
        k = alice.create_key(b["id"])
        client = S3Client(env.endpoint, k["accessKey"], k["secretKey"])
        assert client.get(b["bucketName"], f"{target}/x").body == b"bob's"
        lk = object_lock_key(nc_bob, sql, folder, "x")
        sql("INSERT INTO oc_s3api_locks (lock_key, acquired_at) VALUES (?, ?)", lk, int(time.time()))
        try:
            r = client.put(b["bucketName"], f"{target}/x", b"alice's", headers={"If-Match": "*"})
            assert r.status == 503, (r.status, r.body)
        finally:
            sql("DELETE FROM oc_s3api_locks WHERE lock_key = ?", lk)
    finally:
        unshare(nc_bob, share_id)
        nc_bob.remove(folder)


def test_view_only_etag_is_not_derived_from_the_storage(view_only_bucket):
    """External S3 storage keeps the upstream ETag -- the content MD5 -- as
    Nextcloud's etag, so the placeholder must not be built from it."""
    client, bucket = view_only_bucket
    assert client.head(bucket, "obj").etag == '"0-0"'
    listing = client.list_v2(bucket)
    etags = {c.findtext(f"{NS}Key"): c.findtext(f"{NS}ETag") for c in listing.xml().iter(f"{NS}Contents")}
    assert etags["obj"] == '"0-0"'


@pytest.mark.parametrize("query", ["versionId=abc&versionId=null", "versionId=null&versionId=abc",
                                   "versionId=null&x=1", "versionId=null&versionId"])
def test_copy_source_with_repeated_version_ids_is_refused(s3, bucket, prefix, query):
    src, dst = prefix + "src", prefix + "dst"
    s3.put(bucket, src, b"source")
    s3.put(bucket, dst, b"target")
    r = s3.request("PUT", bucket, dst, headers={"x-amz-copy-source": f"/{bucket}/{src}?{query}"})
    assert r.status == 400, (query, r.status)
    assert s3.get(bucket, dst).body == b"target"


def test_empty_head_condition_is_refused_before_the_hash(s3, nc, sql, env, bucket, prefix):
    """The 400 comes first, not a 503 from hashing a file a writer holds."""
    key = prefix + "obj"
    s3.put(bucket, key, b"abc")
    sql("DELETE FROM oc_s3api_etags WHERE file_id = ?", file_id(nc, f"{env.main.folder}/{key}"))
    lock = storage_lock_key(sql, nc, f"{env.main.folder}/{key}")
    hold_lock(sql, lock)
    try:
        assert s3.head(bucket, key, headers={"If-Match": " "}).status == 400
    finally:
        sql("DELETE FROM oc_file_locks WHERE `key` = ?", lock)
