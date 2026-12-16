"""Bucket CORS: the preflight, the headers on actual requests, `?cors`.

The owner switches CORS on per bucket in the settings (the settings API
here); within that, a readwrite key may set the rules through
PutBucketCors. A preflight is unauthenticated and bucket names are unique
per user only, so it is answered from every bucket by that name; the actual
request is checked against its own bucket alone.
"""
import base64
import hashlib
import secrets
import xml.etree.ElementTree as ET

import pytest
from s3client import NS, S3Client

ORIGIN = "https://app.example.de"


@pytest.fixture
def cors_bucket(nc, env):
    """A fresh bucket with CORS on for ORIGIN; (bucket dict, rw client, ro client)."""
    folder = f"s3t-{env.run_id}-cors-{secrets.token_hex(3)}"
    nc.mkcol(folder)
    b = nc.create_bucket("/" + folder, f"cors-{secrets.token_hex(4)}")
    r = nc.api("PUT", f"/buckets/{b['id']}/cors", {"enabled": True, "origins": [ORIGIN]})
    assert r.status == 200, r.body
    rw = nc.create_key(b["id"], "readwrite")
    ro = nc.create_key(b["id"], "readonly")
    return (r.json(),
            S3Client(env.endpoint, rw["accessKey"], rw["secretKey"]),
            S3Client(env.endpoint, ro["accessKey"], ro["secretKey"]))


def set_cors(nc, bucket_id, **payload):
    r = nc.api("PUT", f"/buckets/{bucket_id}/cors", payload)
    assert r.status == 200, r.body
    return r.json()


def preflight(client, bucket, key="obj", origin=ORIGIN, method="PUT", headers=None):
    h = {}
    if origin is not None:
        h["Origin"] = origin
    if method is not None:
        h["Access-Control-Request-Method"] = method
    if headers is not None:
        h["Access-Control-Request-Headers"] = headers
    return client.options(bucket, key, h)


def cors_headers(r):
    return {k: v for k, v in r.headers.items() if k.startswith("access-control-")}


def assert_refused(r):
    assert r.status == 403, (r.status, r.body)
    assert r.error_code == "AccessForbidden"
    assert cors_headers(r) == {}


def comparable(r):
    """What may not differ between two refusals: status, body without its
    random request id, the headers that are about the response."""
    body = r.xml()
    body.find("RequestId").text = ""
    keep = {"content-type", "vary"} | {k for k in r.headers if k.startswith("access-control-")}
    return r.status, ET.tostring(body), {k: v for k, v in r.headers.items() if k in keep}


# ---- preflight ----------------------------------------------------------------

def test_preflight_allowed(cors_bucket):
    b, s3, _ = cors_bucket
    r = preflight(s3, b["bucketName"], headers="Authorization, X-Amz-Date, x-amz-content-sha256, If-Match")
    assert r.status == 200, r.body
    assert r.body == b""
    assert r.header("access-control-allow-origin") == ORIGIN
    assert "PUT" in r.header("access-control-allow-methods")
    assert r.header("access-control-allow-headers") == "authorization, x-amz-date, x-amz-content-sha256, if-match"
    assert r.header("access-control-max-age") == "3600"
    assert "access-control-allow-credentials" not in r.headers
    assert "Access-Control-Request-Method" in r.header("vary")
    assert "Origin" in r.header("vary")


def test_preflight_on_the_bucket_itself(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.options(b["bucketName"], None, {"Origin": ORIGIN, "Access-Control-Request-Method": "GET"})
    assert r.status == 200
    assert r.header("access-control-allow-origin") == ORIGIN


def test_preflight_cors_off(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=False)
    assert_refused(preflight(s3, b["bucketName"]))


def test_preflight_wrong_origin(cors_bucket):
    b, s3, _ = cors_bucket
    assert_refused(preflight(s3, b["bucketName"], origin="https://evil.example"))
    # Scheme and port count.
    assert_refused(preflight(s3, b["bucketName"], origin="http://app.example.de"))
    assert_refused(preflight(s3, b["bucketName"], origin=ORIGIN + ":8443"))


def test_preflight_method_not_allowed(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=True, rules=[{"allowedOrigins": [ORIGIN], "allowedMethods": ["GET"]}])
    assert preflight(s3, b["bucketName"], method="GET").status == 200
    assert_refused(preflight(s3, b["bucketName"], method="PUT"))


def test_preflight_header_not_allowed(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=True, rules=[{
        "allowedOrigins": [ORIGIN], "allowedMethods": ["PUT"], "allowedHeaders": ["Authorization", "x-amz-*"],
    }])
    r = preflight(s3, b["bucketName"], headers="authorization, X-AMZ-Date")
    assert r.status == 200, r.body
    assert_refused(preflight(s3, b["bucketName"], headers="authorization, if-match"))


def test_preflight_missing_headers(cors_bucket):
    b, s3, _ = cors_bucket
    assert_refused(preflight(s3, b["bucketName"], origin=None))
    assert_refused(preflight(s3, b["bucketName"], method=None))


def test_preflight_refusals_are_indistinguishable(nc, cors_bucket):
    """No telling apart a missing bucket, CORS switched off and a rule that
    does not match: bucket names would be enumerable across users."""
    b, s3, _ = cors_bucket
    wrong_origin = preflight(s3, b["bucketName"], origin="https://evil.example")
    missing = preflight(s3, f"nope-{secrets.token_hex(4)}")
    set_cors(nc, b["id"], enabled=False)
    off = preflight(s3, b["bucketName"])
    assert comparable(wrong_origin) == comparable(missing) == comparable(off)


def test_preflight_endpoint_root_refused(s3):
    r = s3.options(None, None, {"Origin": ORIGIN, "Access-Control-Request-Method": "GET"})
    assert_refused(r)


def test_preflight_wildcard_origin(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=True, origins=["https://*.example.de"])
    r = preflight(s3, b["bucketName"], origin="https://chat.example.de")
    assert r.status == 200
    # The origin is echoed, the pattern is no header value.
    assert r.header("access-control-allow-origin") == "https://chat.example.de"
    assert_refused(preflight(s3, b["bucketName"], origin="https://example.de"))
    assert_refused(preflight(s3, b["bucketName"], origin="http://chat.example.de"))


def test_preflight_star_origin(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=True, origins=["*"])
    r = preflight(s3, b["bucketName"], origin="https://anything.example")
    assert r.status == 200
    assert r.header("access-control-allow-origin") == "*"


def test_preflight_first_rule_wins(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=True, rules=[
        {"allowedOrigins": [ORIGIN], "allowedMethods": ["GET"], "maxAgeSeconds": 1},
        {"allowedOrigins": ["*"], "allowedMethods": ["GET", "PUT"], "maxAgeSeconds": 2},
    ])
    assert preflight(s3, b["bucketName"], method="GET").header("access-control-max-age") == "1"
    r = preflight(s3, b["bucketName"], method="PUT")
    assert r.header("access-control-max-age") == "2"
    assert r.header("access-control-allow-origin") == "*"


def test_same_bucket_name_two_users(nc, nc_bob, env):
    """Bob's bucket has CORS on, the admin's by the same name has not. The
    preflight is answered from Bob's rules -- but the admin's actual
    request gets no CORS headers, it is checked against its own bucket."""
    bucket_name = f"twin-{secrets.token_hex(4)}"
    folders = []
    for who in (nc, nc_bob):
        folder = f"s3t-{env.run_id}-twin-{secrets.token_hex(3)}"
        who.mkcol(folder)
        folders.append(who.create_bucket("/" + folder, bucket_name))
    admin_bucket, bob_bucket = folders
    set_cors(nc_bob, bob_bucket["id"], enabled=True, origins=[ORIGIN])

    admin_key = nc.create_key(admin_bucket["id"])
    admin = S3Client(env.endpoint, admin_key["accessKey"], admin_key["secretKey"])
    bob_key = nc_bob.create_key(bob_bucket["id"])
    bob = S3Client(env.endpoint, bob_key["accessKey"], bob_key["secretKey"])

    assert preflight(admin, bucket_name).status == 200

    r = admin.put(bucket_name, "x", b"admin", headers={"Origin": ORIGIN})
    assert r.status == 200
    assert cors_headers(r) == {}

    r = bob.put(bucket_name, "x", b"bob", headers={"Origin": ORIGIN})
    assert r.status == 200
    assert r.header("access-control-allow-origin") == ORIGIN

    # Errors about the key come after the bucket is resolved: still only
    # the admin's own rules, none.
    for key in ("k" * 1100, "a//b"):
        r = admin.get(bucket_name, key, headers={"Origin": ORIGIN})
        assert r.status == 400, (key, r.status)
        assert cors_headers(r) == {}, key


# ---- actual requests --------------------------------------------------------------

def test_get_and_put_carry_cors_headers(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.put(b["bucketName"], "obj", b"hello", headers={"Origin": ORIGIN})
    assert r.status == 200
    assert r.header("access-control-allow-origin") == ORIGIN
    assert "ETag" in r.header("access-control-expose-headers")
    assert r.header("vary") == "Origin"

    r = s3.get(b["bucketName"], "obj", headers={"Origin": ORIGIN})
    assert r.status == 200
    assert r.body == b"hello"
    assert r.header("access-control-allow-origin") == ORIGIN
    assert "ETag" in r.header("access-control-expose-headers")


def test_listing_carries_cors_headers(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.request("GET", b["bucketName"], query={"list-type": "2"}, headers={"Origin": ORIGIN})
    assert r.status == 200
    assert r.header("access-control-allow-origin") == ORIGIN


def test_precondition_failed_carries_cors_headers(cors_bucket):
    b, s3, _ = cors_bucket
    s3.put(b["bucketName"], "obj", b"v1")
    r = s3.put(b["bucketName"], "obj", b"v2", headers={"Origin": ORIGIN, "If-Match": '"0000"'})
    assert r.status == 412
    assert r.header("access-control-allow-origin") == ORIGIN
    r = s3.put(b["bucketName"], "obj", b"v2", headers={"Origin": ORIGIN, "If-None-Match": "*"})
    assert r.status == 412
    assert r.header("access-control-allow-origin") == ORIGIN


def test_not_found_carries_cors_headers(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.get(b["bucketName"], "missing", headers={"Origin": ORIGIN})
    assert r.status == 404
    assert r.error_code == "NoSuchKey"
    assert r.header("access-control-allow-origin") == ORIGIN


def test_head_carries_cors_headers(cors_bucket):
    b, s3, _ = cors_bucket
    s3.put(b["bucketName"], "obj", b"hello")
    r = s3.head(b["bucketName"], "obj", headers={"Origin": ORIGIN})
    assert r.status == 200
    assert r.body == b""
    assert r.header("content-length") == "5"
    assert r.header("access-control-allow-origin") == ORIGIN
    r = s3.head(b["bucketName"], "missing", headers={"Origin": ORIGIN})
    assert r.status == 404
    assert r.body == b""
    assert r.header("access-control-allow-origin") == ORIGIN


def test_bad_signature_carries_cors_headers(cors_bucket):
    """Before the request is authenticated, it is answered as a preflight
    would be, so a browser client can read the error."""
    b, s3, _ = cors_bucket
    r = s3.get(b["bucketName"], "obj", headers={"Origin": ORIGIN}, secret="wrong" * 8)
    assert r.status == 403
    assert r.error_code == "SignatureDoesNotMatch"
    assert r.header("access-control-allow-origin") == ORIGIN


def test_no_origin_no_cors_headers(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.put(b["bucketName"], "obj", b"x")
    assert r.status == 200
    assert cors_headers(r) == {}
    assert r.header("vary") == "Origin"


def test_cors_off_no_headers(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=False)
    r = s3.put(b["bucketName"], "obj", b"x", headers={"Origin": ORIGIN})
    assert r.status == 200
    assert cors_headers(r) == {}


def test_other_origin_no_headers(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.put(b["bucketName"], "obj", b"x", headers={"Origin": "https://evil.example"})
    assert r.status == 200
    assert cors_headers(r) == {}


def test_method_not_in_rule_no_headers(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=True, rules=[{"allowedOrigins": [ORIGIN], "allowedMethods": ["GET"]}])
    r = s3.put(b["bucketName"], "obj", b"x", headers={"Origin": ORIGIN})
    assert r.status == 200
    assert cors_headers(r) == {}
    r = s3.get(b["bucketName"], "obj", headers={"Origin": ORIGIN})
    assert r.header("access-control-allow-origin") == ORIGIN
    # No ExposeHeader in this rule.
    assert "access-control-expose-headers" not in r.headers


def test_complete_multipart_carries_cors_headers(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.request("POST", b["bucketName"], "mp", query={"uploads": ""})
    upload_id = r.xml().findtext(f"{NS}UploadId")
    part = s3.request("PUT", b["bucketName"], "mp", b"part", query={"partNumber": "1", "uploadId": upload_id})
    body = (f"<CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>{part.etag}</ETag></Part>"
            "</CompleteMultipartUpload>").encode()
    r = s3.request("POST", b["bucketName"], "mp", body, query={"uploadId": upload_id}, headers={"Origin": ORIGIN})
    assert r.status == 200, r.body
    assert r.header("access-control-allow-origin") == ORIGIN


# ---- ?cors ----------------------------------------------------------------------

CONFIG = """<CORSConfiguration xmlns="http://s3.amazonaws.com/doc/2006-03-01/">
  <CORSRule>
    <ID>browser</ID>
    <AllowedOrigin>https://*.example.de</AllowedOrigin>
    <AllowedMethod>GET</AllowedMethod>
    <AllowedMethod>PUT</AllowedMethod>
    <AllowedHeader>*</AllowedHeader>
    <ExposeHeader>ETag</ExposeHeader>
    <MaxAgeSeconds>600</MaxAgeSeconds>
  </CORSRule>
  <CORSRule>
    <AllowedOrigin>*</AllowedOrigin>
    <AllowedMethod>GET</AllowedMethod>
  </CORSRule>
</CORSConfiguration>"""


def put_cors(client, bucket, body):
    if isinstance(body, str):
        body = body.encode()
    return client.request("PUT", bucket, body=body, query={"cors": ""},
                          headers={"Content-Type": "application/xml",
                                   "Content-MD5": base64.b64encode(hashlib.md5(body).digest()).decode()})


def test_cors_roundtrip(nc, cors_bucket):
    b, s3, _ = cors_bucket
    r = put_cors(s3, b["bucketName"], CONFIG)
    assert r.status == 200, r.body

    r = s3.request("GET", b["bucketName"], query={"cors": ""})
    assert r.status == 200
    rules = r.xml().findall(f"{NS}CORSRule")
    assert len(rules) == 2
    assert rules[0].findtext(f"{NS}ID") == "browser"
    assert [e.text for e in rules[0].findall(f"{NS}AllowedMethod")] == ["GET", "PUT"]
    assert rules[0].findtext(f"{NS}MaxAgeSeconds") == "600"
    assert rules[1].findtext(f"{NS}AllowedOrigin") == "*"

    # In effect, and visible in the settings as rules the page cannot edit.
    r = preflight(s3, b["bucketName"], origin="https://x.example.de", method="PUT")
    assert r.status == 200
    assert r.header("access-control-max-age") == "600"
    listed = {x["id"]: x for x in nc.api("GET", "/buckets").json()}
    assert listed[b["id"]]["cors"]["origins"] is None
    assert len(listed[b["id"]]["cors"]["rules"]) == 2

    r = s3.request("DELETE", b["bucketName"], query={"cors": ""})
    assert r.status == 204
    assert s3.request("GET", b["bucketName"], query={"cors": ""}).error_code == "NoSuchCORSConfiguration"
    # The owner's switch stays on.
    listed = {x["id"]: x for x in nc.api("GET", "/buckets").json()}
    assert listed[b["id"]]["cors"]["enabled"] is True
    assert_refused(preflight(s3, b["bucketName"]))


def test_cors_with_boto(env, nc, cors_bucket):
    import boto3
    from botocore.config import Config
    b, _, _ = cors_bucket
    k = nc.create_key(b["id"], "readwrite")
    boto = boto3.client("s3", endpoint_url=env.endpoint, aws_access_key_id=k["accessKey"],
                        aws_secret_access_key=k["secretKey"], region_name="us-east-1",
                        config=Config(signature_version="s3v4", s3={"addressing_style": "path"}))
    config = {"CORSRules": [{"AllowedOrigins": ["https://a.example"], "AllowedMethods": ["GET"],
                             "ExposeHeaders": ["ETag"], "MaxAgeSeconds": 10}]}
    boto.put_bucket_cors(Bucket=b["bucketName"], CORSConfiguration=config)
    got = boto.get_bucket_cors(Bucket=b["bucketName"])["CORSRules"]
    assert got[0]["AllowedOrigins"] == ["https://a.example"]
    assert got[0]["MaxAgeSeconds"] == 10
    boto.delete_bucket_cors(Bucket=b["bucketName"])


def test_cors_put_and_delete_are_idempotent(cors_bucket):
    """The same rules twice, and DELETE twice: still success. MySQL without
    FOUND_ROWS counts 0 changed rows the second time."""
    b, s3, _ = cors_bucket
    assert put_cors(s3, b["bucketName"], CONFIG).status == 200
    r = put_cors(s3, b["bucketName"], CONFIG)
    assert r.status == 200, r.body
    assert s3.request("DELETE", b["bucketName"], query={"cors": ""}).status == 204
    r = s3.request("DELETE", b["bucketName"], query={"cors": ""})
    assert r.status == 204, r.body


def test_cors_non_ascii_id_roundtrip(cors_bucket):
    """Stored as escaped JSON, so any column charset takes it."""
    b, s3, _ = cors_bucket
    r = put_cors(s3, b["bucketName"], "<CORSConfiguration>" + rule(extra="<ID>m\u00fcnchen \U0001F680</ID>")
                 + "</CORSConfiguration>")
    assert r.status == 200, r.body
    r = s3.request("GET", b["bucketName"], query={"cors": ""})
    assert r.xml().find(f"{NS}CORSRule").findtext(f"{NS}ID") == "m\u00fcnchen \U0001F680"


def test_cors_readonly_key(cors_bucket):
    b, s3, ro = cors_bucket
    assert ro.request("GET", b["bucketName"], query={"cors": ""}).status == 200
    r = put_cors(ro, b["bucketName"], CONFIG)
    assert r.status == 403
    assert r.error_code == "AccessDenied"
    r = ro.request("DELETE", b["bucketName"], query={"cors": ""})
    assert r.status == 403


def test_cors_switched_off_in_the_settings(nc, cors_bucket):
    b, s3, _ = cors_bucket
    set_cors(nc, b["id"], enabled=False)
    r = put_cors(s3, b["bucketName"], CONFIG)
    assert r.status == 403
    assert r.error_code == "AccessDenied"
    assert b"disabled" in r.body
    assert s3.request("DELETE", b["bucketName"], query={"cors": ""}).status == 403
    r = s3.request("GET", b["bucketName"], query={"cors": ""})
    assert r.status == 404
    assert r.error_code == "NoSuchCORSConfiguration"
    # A key cannot turn it on.
    listed = {x["id"]: x for x in nc.api("GET", "/buckets").json()}
    assert listed[b["id"]]["cors"]["enabled"] is False


def rule(origin="https://a.example", method="GET", extra=""):
    return f"<CORSRule><AllowedOrigin>{origin}</AllowedOrigin><AllowedMethod>{method}</AllowedMethod>{extra}</CORSRule>"


@pytest.mark.parametrize("body,code", [
    ("not xml", "MalformedXML"),
    ("<CORSConfiguration></CORSConfiguration>", "MalformedXML"),
    ("<Other>" + rule() + "</Other>", "MalformedXML"),
    ("<CORSConfiguration><CORSRule><AllowedMethod>GET</AllowedMethod></CORSRule></CORSConfiguration>", "MalformedXML"),
    ("<CORSConfiguration>" + rule(method="PATCH") + "</CORSConfiguration>", "InvalidRequest"),
    ("<CORSConfiguration>" + rule(origin="https://*.*.example") + "</CORSConfiguration>", "InvalidRequest"),
    ("<CORSConfiguration>" + rule(origin="https://a.example/path") + "</CORSConfiguration>", "InvalidRequest"),
    ("<CORSConfiguration>" + rule(origin="https://m\u00fcnchen.de") + "</CORSConfiguration>", "InvalidRequest"),
    ("<CORSConfiguration>" + rule(extra="<AllowedHeader>x-*-*</AllowedHeader>") + "</CORSConfiguration>", "InvalidRequest"),
    ("<CORSConfiguration>" + rule(extra="<MaxAgeSeconds>-1</MaxAgeSeconds>") + "</CORSConfiguration>", "MalformedXML"),
    ("<CORSConfiguration>" + rule(extra="<ID>" + "x" * 256 + "</ID>") + "</CORSConfiguration>", "InvalidRequest"),
    ("<CORSConfiguration>" + rule() * 101 + "</CORSConfiguration>", "MalformedXML"),
    ("<CORSConfiguration>" + rule(extra="<AllowedOrign>x</AllowedOrign>") + "</CORSConfiguration>", "MalformedXML"),
    ("<CORSConfiguration>" + rule() + "<Bogus/></CORSConfiguration>", "MalformedXML"),
    ("<CORSConfiguration>" + rule(extra="<AllowedHeader>a b</AllowedHeader>") + "</CORSConfiguration>", "InvalidRequest"),
    ('<!DOCTYPE CORSConfiguration [<!ENTITY o "https://a.example">]><CORSConfiguration>'
     + rule(origin="&o;") + "</CORSConfiguration>", "MalformedXML"),
], ids=["not-xml", "no-rules", "wrong-root", "no-origin", "bad-method", "two-stars", "origin-path",
        "idn-origin", "header-two-stars", "negative-max-age", "long-id", "101-rules", "unknown-in-rule",
        "unknown-in-config", "bad-header-name", "dtd"])
def test_cors_bad_config(cors_bucket, body, code):
    b, s3, _ = cors_bucket
    r = put_cors(s3, b["bucketName"], body)
    assert r.status == 400, (r.status, r.body)
    assert r.error_code == code


def test_cors_100_rules_are_fine(cors_bucket):
    b, s3, _ = cors_bucket
    r = put_cors(s3, b["bucketName"], "<CORSConfiguration>" + rule() * 100 + "</CORSConfiguration>")
    assert r.status == 200, r.body


def test_cors_config_too_large(cors_bucket):
    b, s3, _ = cors_bucket
    big = "".join(rule(extra="<ExposeHeader>x-" + "a" * 700 + "</ExposeHeader>") for _ in range(100))
    r = put_cors(s3, b["bucketName"], "<CORSConfiguration>" + big + "</CORSConfiguration>")
    assert r.status == 400
    assert r.error_code == "MaxMessageLengthExceeded"


def test_cors_config_too_large_to_store(cors_bucket):
    """Under 64 KiB of XML, over the 60 KiB a TEXT column safely holds as
    JSON: refused, not a database error."""
    b, s3, _ = cors_bucket
    big = "".join(rule(extra="<ExposeHeader>x-" + "a" * 500 + "</ExposeHeader>") for _ in range(100))
    body = "<CORSConfiguration>" + big + "</CORSConfiguration>"
    assert len(body) < 64 * 1024
    r = put_cors(s3, b["bucketName"], body)
    assert r.status == 400, r.body
    assert r.error_code == "InvalidRequest"


def test_broken_stored_rules_give_the_same_refusal(sql, cors_bucket):
    """A row the app would never write still answers the uniform 403, not
    an HTML 500."""
    b, s3, _ = cors_bucket
    sql("UPDATE oc_s3api_buckets SET cors_rules = ? WHERE id = ?", '[{"allowedOrigins": ["*"]}]', b["id"])
    assert_refused(preflight(s3, b["bucketName"]))
    r = s3.get(b["bucketName"], "missing", headers={"Origin": ORIGIN})
    assert r.status == 404
    assert cors_headers(r) == {}


def test_toggle_keeps_rules_set_by_a_key(nc, cors_bucket):
    """Switching off and on in the settings sends only the switch: what a
    key set stays."""
    b, s3, _ = cors_bucket
    assert put_cors(s3, b["bucketName"], CONFIG).status == 200
    set_cors(nc, b["id"], enabled=False)
    cors = set_cors(nc, b["id"], enabled=True)["cors"]
    assert len(cors["rules"]) == 2


def test_cors_put_needs_a_bound_body(cors_bucket):
    """As DeleteObjects: Content-MD5 or a checksum, or a literal payload hash."""
    b, s3, _ = cors_bucket
    r = s3.request("PUT", b["bucketName"], body=CONFIG.encode(), query={"cors": ""},
                   payload_hash="UNSIGNED-PAYLOAD")
    assert r.status == 400
    assert r.error_code == "InvalidRequest"


def test_cors_put_bad_md5(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.request("PUT", b["bucketName"], body=CONFIG.encode(), query={"cors": ""},
                   headers={"Content-MD5": base64.b64encode(hashlib.md5(b"other").digest()).decode()})
    assert r.status == 400
    assert r.error_code in ("BadDigest", "InvalidDigest")


def test_object_level_cors_not_implemented(cors_bucket):
    b, s3, _ = cors_bucket
    s3.put(b["bucketName"], "obj", b"keep")
    r = s3.request("GET", b["bucketName"], "obj", query={"cors": ""})
    assert r.status == 501
    assert r.error_code == "NotImplemented"
    r = s3.put(b["bucketName"], "obj", b"<x/>", query={"cors": ""})
    assert r.status == 501
    assert s3.get(b["bucketName"], "obj").body == b"keep"


def test_cors_post_not_allowed(cors_bucket):
    b, s3, _ = cors_bucket
    r = s3.request("POST", b["bucketName"], query={"cors": ""})
    assert r.status == 405
