"""Multipart uploads, UploadPartCopy and the scratch area."""
import hashlib
import os
import secrets
import time
from concurrent.futures import ThreadPoolExecutor

import pytest
from botocore.exceptions import ClientError
from conftest import object_lock_key
from s3client import NS, S3Client

MiB = 1024 * 1024


def compound_etag(parts):
    digest = hashlib.md5(b"".join(hashlib.md5(p).digest() for p in parts)).hexdigest()
    return f'"{digest}-{len(parts)}"'


def error_code(excinfo):
    return excinfo.value.response["Error"]["Code"]


@pytest.fixture
def upload(boto, bucket, prefix):
    """Start an upload; abort it afterwards unless the test completed it."""
    key = prefix + "big.bin"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    yield key, upload_id
    try:
        boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)
    except ClientError:
        pass


def put_part(boto, bucket, key, upload_id, number, data):
    return boto.upload_part(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=number, Body=data)["ETag"]


def complete(boto, bucket, key, upload_id, parts):
    return boto.complete_multipart_upload(
        Bucket=bucket, Key=key, UploadId=upload_id,
        MultipartUpload={"Parts": [{"PartNumber": n, "ETag": e} for n, e in parts]},
    )


def test_complete_upload(boto, s3, bucket, upload):
    key, upload_id = upload
    parts = [os.urandom(5 * MiB), b"tail"]
    etags = [put_part(boto, bucket, key, upload_id, i + 1, p) for i, p in enumerate(parts)]
    assert etags == [f'"{hashlib.md5(p).hexdigest()}"' for p in parts]

    out = complete(boto, bucket, key, upload_id, list(zip([1, 2], etags)))
    assert out["ETag"] == compound_etag(parts)

    r = s3.get(bucket, key)
    assert r.body == b"".join(parts)
    # The compound ETag is recorded, not replaced by a content hash on read.
    assert r.etag == compound_etag(parts)
    assert s3.head(bucket, key).etag == compound_etag(parts)

    uploads = boto.list_multipart_uploads(Bucket=bucket).get("Uploads", [])
    assert upload_id not in [u["UploadId"] for u in uploads]


def test_list_parts_and_uploads(boto, bucket, upload):
    key, upload_id = upload
    put_part(boto, bucket, key, upload_id, 2, b"two")
    put_part(boto, bucket, key, upload_id, 1, b"one!")

    parts = boto.list_parts(Bucket=bucket, Key=key, UploadId=upload_id)["Parts"]
    assert [(p["PartNumber"], p["Size"]) for p in parts] == [(1, 4), (2, 3)]
    assert parts[0]["ETag"] == f'"{hashlib.md5(b"one!").hexdigest()}"'

    uploads = boto.list_multipart_uploads(Bucket=bucket)["Uploads"]
    assert (key, upload_id) in [(u["Key"], u["UploadId"]) for u in uploads]


def test_reuploading_a_part_replaces_it(boto, s3, bucket, upload):
    key, upload_id = upload
    put_part(boto, bucket, key, upload_id, 1, b"first")
    etag = put_part(boto, bucket, key, upload_id, 1, b"second")
    complete(boto, bucket, key, upload_id, [(1, etag)])
    assert s3.get(bucket, key).body == b"second"


def test_abort(boto, s3, bucket, upload):
    key, upload_id = upload
    put_part(boto, bucket, key, upload_id, 1, b"x")
    boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)

    with pytest.raises(ClientError) as e:
        boto.list_parts(Bucket=bucket, Key=key, UploadId=upload_id)
    assert error_code(e) == "NoSuchUpload"
    assert s3.get(bucket, key).status == 404


@pytest.mark.parametrize("finish", ["complete", "abort"])
def test_finished_upload_leaves_nothing_behind(boto, s3, nc, env, container, datadir, bucket, prefix, finish):
    """Regression: up to 1.5.4 a finished upload moved its parts -- and the
    emptied scratch folder -- into the owner's trash bin, and a part uploaded
    twice left a file version behind that nothing ever removed."""
    scratch = f"{env.main.folder}/.s3-uploads"

    def scratch_in_trash():
        return sorted(loc for loc in nc.trash() if loc == scratch or loc.startswith(scratch + "/"))

    before = scratch_in_trash()
    key = prefix + "big.bin"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    put_part(boto, bucket, key, upload_id, 1, b"first try")
    etag = put_part(boto, bucket, key, upload_id, 1, b"second try")
    if finish == "complete":
        complete(boto, bucket, key, upload_id, [(1, etag)])
        assert s3.get(bucket, key).body == b"second try"
    else:
        boto.abort_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id)

    assert scratch_in_trash() == before
    versions = f"{datadir}/{nc.user}/files_versions/{scratch}/{upload_id}"
    assert container("sh", "-c", f"ls -A '{versions}' 2>/dev/null || true") == ""


def test_part_below_minimum_size(boto, bucket, upload):
    key, upload_id = upload
    e1 = put_part(boto, bucket, key, upload_id, 1, b"small")
    e2 = put_part(boto, bucket, key, upload_id, 2, b"last")
    with pytest.raises(ClientError) as e:
        complete(boto, bucket, key, upload_id, [(1, e1), (2, e2)])
    assert error_code(e) == "EntityTooSmall"


def test_parts_out_of_order(boto, bucket, upload):
    key, upload_id = upload
    e1 = put_part(boto, bucket, key, upload_id, 1, b"a")
    e2 = put_part(boto, bucket, key, upload_id, 2, b"b")
    with pytest.raises(ClientError) as e:
        complete(boto, bucket, key, upload_id, [(2, e2), (1, e1)])
    assert error_code(e) == "InvalidPartOrder"


@pytest.mark.parametrize("parts", [[(1, '"0000"')], [(2, None)]], ids=["wrong-etag", "missing-part"])
def test_invalid_part(boto, bucket, upload, parts):
    key, upload_id = upload
    etag = put_part(boto, bucket, key, upload_id, 1, b"a")
    parts = [(n, e or etag) for n, e in parts]
    with pytest.raises(ClientError) as e:
        complete(boto, bucket, key, upload_id, parts)
    assert error_code(e) == "InvalidPart"


def test_upload_id_is_bound_to_its_key(boto, bucket, prefix, upload):
    _, upload_id = upload
    with pytest.raises(ClientError) as e:
        boto.upload_part(Bucket=bucket, Key=prefix + "other", UploadId=upload_id, PartNumber=1, Body=b"x")
    assert error_code(e) == "NoSuchUpload"


@pytest.mark.parametrize("upload_id", ["0" * 32, "../../etc", "NOTHEX" * 6])
def test_unknown_upload_id(s3, bucket, prefix, upload_id):
    r = s3.put(bucket, prefix + "x", b"x", query={"uploadId": upload_id, "partNumber": "1"})
    assert r.status == 404
    assert r.error_code == "NoSuchUpload"


@pytest.mark.parametrize("number,status", [("0", 400), ("10001", 400), ("abc", 400)])
def test_part_number_bounds(s3, bucket, upload, number, status):
    key, upload_id = upload
    r = s3.put(bucket, key, b"x", query={"uploadId": upload_id, "partNumber": number})
    assert r.status == status
    assert r.error_code == "InvalidArgument"


def test_upload_part_without_number(s3, bucket, upload):
    key, upload_id = upload
    r = s3.put(bucket, key, b"x", query={"uploadId": upload_id})
    assert r.status == 400
    assert r.error_code == "InvalidRequest"


def test_complete_with_malformed_body(s3, bucket, upload):
    key, upload_id = upload
    for body in (b"", b"<CompleteMultipartUpload><Part>", b"<CompleteMultipartUpload/>"):
        r = s3.request("POST", bucket, key, body, query={"uploadId": upload_id})
        assert r.status == 400, body
        assert r.error_code == "MalformedXML"


def test_initiate_with_valueless_uploads(s3, boto, bucket, prefix):
    """`?uploads` without `=`, as the SDKs send it."""
    r = s3.request("POST", bucket, prefix + "x", query={"uploads": ""}, raw_query="uploads")
    assert r.status == 200
    root = r.xml()
    assert root.findtext(f"{NS}Key") == prefix + "x"
    upload_id = root.findtext(f"{NS}UploadId")
    boto.abort_multipart_upload(Bucket=bucket, Key=prefix + "x", UploadId=upload_id)


def test_upload_part_copy_composes_objects(boto, s3, bucket, prefix, upload):
    key, upload_id = upload
    first = os.urandom(5 * MiB)
    s3.put(bucket, prefix + "first", first)
    s3.put(bucket, prefix + "second", b"0123456789")

    e1 = boto.upload_part_copy(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=1,
                               CopySource={"Bucket": bucket, "Key": prefix + "first"})["CopyPartResult"]["ETag"]
    e2 = boto.upload_part_copy(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=2,
                               CopySource={"Bucket": bucket, "Key": prefix + "second"},
                               CopySourceRange="bytes=2-5")["CopyPartResult"]["ETag"]
    complete(boto, bucket, key, upload_id, [(1, e1), (2, e2)])

    assert s3.get(bucket, key).body == first + b"2345"


@pytest.mark.parametrize("spec", ["bytes=5-2", "bytes=0-10", "bytes=3-", "items=0-1"])
def test_upload_part_copy_bad_range(s3, bucket, prefix, upload, spec):
    key, upload_id = upload
    s3.put(bucket, prefix + "src", b"0123456789")
    r = s3.put(bucket, key, query={"uploadId": upload_id, "partNumber": "1"},
               headers={"x-amz-copy-source": f"{bucket}/{prefix}src", "x-amz-copy-source-range": spec})
    assert r.status == 400
    assert r.error_code == "InvalidArgument"


def test_upload_file_with_multipart(boto_factory, s3, bucket, prefix, tmp_path):
    """The high level transfer path, the way backup tools use it."""
    from boto3.s3.transfer import TransferConfig

    data = os.urandom(11 * MiB)
    path = tmp_path / "blob"
    path.write_bytes(data)
    cfg = TransferConfig(multipart_threshold=5 * MiB, multipart_chunksize=5 * MiB, max_concurrency=3)
    boto_factory().upload_file(str(path), bucket, prefix + "blob", Config=cfg)

    r = s3.get(bucket, prefix + "blob")
    assert r.body == data
    assert r.etag.endswith('-3"')


# ---- listing uploads and parts ------------------------------------------------

def test_readonly_cannot_list_uploads_or_parts(boto, s3_ro, bucket, upload):
    """Uploads in flight are the writers' business: keys, part ETags and sizes
    of objects that do not exist yet."""
    key, upload_id = upload
    put_part(boto, bucket, key, upload_id, 1, b"secret part")
    r = s3_ro.request("GET", bucket, query={"uploads": ""}, raw_query="uploads")
    assert r.status == 403
    assert r.error_code == "AccessDenied"
    r = s3_ro.request("GET", bucket, key, query={"uploadId": upload_id})
    assert r.status == 403
    assert r.error_code == "AccessDenied"


def test_list_parts_pages(boto, bucket, upload):
    key, upload_id = upload
    for n in (1, 2, 3):
        put_part(boto, bucket, key, upload_id, n, bytes([n]))

    first = boto.list_parts(Bucket=bucket, Key=key, UploadId=upload_id, MaxParts=2)
    assert [p["PartNumber"] for p in first["Parts"]] == [1, 2]
    assert first["IsTruncated"] is True
    assert first["NextPartNumberMarker"] == 2

    rest = boto.list_parts(Bucket=bucket, Key=key, UploadId=upload_id, PartNumberMarker=2)
    assert [p["PartNumber"] for p in rest["Parts"]] == [3]
    assert rest["IsTruncated"] is False
    # ETags come from the record putPart() made, and match the content.
    assert rest["Parts"][0]["ETag"] == f'"{hashlib.md5(bytes([3])).hexdigest()}"'


def test_list_uploads_pages(boto, bucket, prefix):
    keys = [prefix + k for k in ("a", "b", "c")]
    ids = [boto.create_multipart_upload(Bucket=bucket, Key=k)["UploadId"] for k in keys]
    try:
        paginator = boto.get_paginator("list_multipart_uploads")
        pages = list(paginator.paginate(Bucket=bucket, Prefix=prefix, PaginationConfig={"PageSize": 2}))
        assert [p["IsTruncated"] for p in pages] == [True, False]
        assert [u["Key"] for p in pages for u in p.get("Uploads", [])] == keys
    finally:
        for k, i in zip(keys, ids):
            boto.abort_multipart_upload(Bucket=bucket, Key=k, UploadId=i)


def fake_uploads(sql, bucket_id, prefix, created_at, n=1000):
    """`n` upload rows without parts, in one statement any database takes."""
    params = []
    for i in range(n):
        params += [f"{i:032x}", bucket_id, f"{prefix}fake{i}", "admin", created_at]
    sql("INSERT INTO oc_s3api_uploads (upload_id, bucket_id, object_key, user_id, created_at) VALUES "
        + ", ".join(["(?, ?, ?, ?, ?)"] * n), *params)


def test_uploads_in_flight_are_capped(s3, sql, env, bucket, prefix):
    """Every upload is a row and a folder until it is finished or a week old."""
    fake_uploads(sql, env.main.id, prefix, "2030-01-01 00:00:00")
    try:
        r = s3.request("POST", bucket, prefix + "one-more", query={"uploads": ""}, raw_query="uploads")
        assert r.status == 400
        assert r.error_code == "InvalidRequest"
    finally:
        sql("DELETE FROM oc_s3api_uploads WHERE object_key LIKE ?", prefix + "fake%")


def test_expired_uploads_make_room_at_the_cap(s3, sql, env, bucket, prefix):
    """A client that crashed through a thousand uploads must not lock the
    bucket for the days the cleanup job takes: once they are past their age,
    a new upload clears some away itself."""
    fake_uploads(sql, env.main.id, prefix, "2000-01-01 00:00:00")
    try:
        r = s3.request("POST", bucket, prefix + "one-more", query={"uploads": ""}, raw_query="uploads")
        assert r.status == 200, r.body
        left = sql("SELECT COUNT(*) AS n FROM oc_s3api_uploads WHERE object_key LIKE ?", prefix + "fake%")
        assert left == [{"n": 950}]
        s3.request("DELETE", bucket, prefix + "one-more", query={"uploadId": r.xml().findtext(f"{NS}UploadId")})
    finally:
        sql("DELETE FROM oc_s3api_uploads WHERE object_key LIKE ?", prefix + "fake%")


# ---- 1.7.3 ------------------------------------------------------------------

def test_first_parts_in_parallel(boto, bucket, upload):
    """SDKs send the first parts at once. Up to 1.7.2 each of them created
    the upload's folder, and Nextcloud refused the losers with a 403 that no
    client retries; the folder is made with the upload now."""
    key, upload_id = upload
    with ThreadPoolExecutor(8) as pool:
        etags = list(pool.map(lambda n: put_part(boto, bucket, key, upload_id, n, b"part %d" % n), range(1, 9)))
    assert etags == [f'"{hashlib.md5(b"part %d" % n).hexdigest()}"' for n in range(1, 9)]


@pytest.mark.parametrize("condition", [{"IfNoneMatch": "*"}, {"IfMatch": '"0123"'}])
def test_complete_honours_conditions(boto, s3, bucket, upload, condition):
    """Up to 1.7.2 ignored. A failed condition leaves the upload as it was,
    as on S3, so it can still be completed or aborted."""
    key, upload_id = upload
    s3.put(bucket, key, b"current")
    etag = put_part(boto, bucket, key, upload_id, 1, b"replacement")
    parts = {"Parts": [{"PartNumber": 1, "ETag": etag}]}

    with pytest.raises(ClientError) as e:
        boto.complete_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id, MultipartUpload=parts, **condition)
    assert error_code(e) == "PreconditionFailed"
    assert s3.get(bucket, key).body == b"current"

    current = s3.head(bucket, key).etag
    boto.complete_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id, MultipartUpload=parts, IfMatch=current)
    assert s3.get(bucket, key).body == b"replacement"


def test_compound_etag_works_for_compare_and_swap(boto, s3, sql, bucket, upload):
    """What gits3 relies on: the ETag CompleteMultipartUpload returns is the
    object's version from then on, also for a row recorded before 1.7.3 --
    without Nextcloud's etag -- which is completed on first read."""
    key, upload_id = upload
    etag = put_part(boto, bucket, key, upload_id, 1, b"tail")
    out = complete(boto, bucket, key, upload_id, [(1, etag)])
    compound = out["ETag"]

    # By file id: the same content from earlier runs on a reused instance
    # (KEEP=1) has the same compound ETag.
    (row,) = sql("SELECT e.file_id FROM oc_s3api_etags e JOIN oc_filecache f ON f.fileid = e.file_id "
                 "WHERE e.etag = ? AND f.path LIKE ?", compound.strip('"'), "%/" + key)
    sql("UPDATE oc_s3api_etags SET nc_etag = NULL WHERE file_id = ?", row["file_id"])
    assert s3.head(bucket, key).etag == compound
    assert sql("SELECT nc_etag FROM oc_s3api_etags WHERE file_id = ?", row["file_id"])[0]["nc_etag"] is not None
    assert s3.head(bucket, key).etag == compound
    assert s3.put(bucket, key, b"next", headers={"If-Match": compound}).status == 200


def test_upload_part_copy_source_condition(boto, s3, bucket, upload, prefix):
    key, upload_id = upload
    s3.put(bucket, prefix + "src", b"source")
    with pytest.raises(ClientError) as e:
        boto.upload_part_copy(Bucket=bucket, Key=key, UploadId=upload_id, PartNumber=1,
                              CopySource={"Bucket": bucket, "Key": prefix + "src"}, CopySourceIfMatch='"0123"')
    assert error_code(e) == "PreconditionFailed"


def test_scratch_folder_of_another_user_is_not_used(make_user, nc_bob, env):
    """A bucket on the home folder, and someone shares a folder named
    `.s3-uploads` with its owner: up to 1.7.2 the parts went into that
    share, to its owner, and pruning would have deleted it."""
    from test_bucket import share_with, unshare
    owner = make_user()
    trap = f"s3t-{env.run_id}-trap-{secrets.token_hex(2)}"
    nc_bob.mkcol(trap)
    nc_bob.mkcol(f"{trap}/.s3-uploads")
    share_id, target = share_with(nc_bob, f"{trap}/.s3-uploads", owner)
    try:
        assert target == ".s3-uploads"
        b = owner.create_bucket("/", f"home-{secrets.token_hex(3)}")
        k = owner.create_key(b["id"])
        client = S3Client(env.endpoint, k["accessKey"], k["secretKey"])

        r = client.request("POST", b["bucketName"], "big.bin", query={"uploads": ""}, raw_query="uploads")
        assert r.status == 403
        assert r.error_code == "AccessDenied"
        assert client.put(b["bucketName"], "plain", b"still works").status == 200
        assert nc_bob.exists(f"{trap}/.s3-uploads")
        listing = nc_bob.http("PROPFIND", nc_bob.dav_path(f"{trap}/.s3-uploads"), headers={"Depth": "1"})
        assert listing.body.count(b"<d:response>") == 1
    finally:
        unshare(nc_bob, share_id)
        nc_bob.remove(trap)


def test_deleting_a_bucket_drops_its_uploads(nc, sql, env):
    """Up to 1.7.2 the parts stayed in the folder, and the cleanup job could
    not find them any more once the bucket record was gone."""
    folder = f"s3t-{env.run_id}-del-{secrets.token_hex(2)}"
    nc.mkcol(folder)
    b = nc.create_bucket("/" + folder, f"del-{secrets.token_hex(3)}")
    k = nc.create_key(b["id"])
    client = S3Client(env.endpoint, k["accessKey"], k["secretKey"])
    r = client.request("POST", b["bucketName"], "big.bin", query={"uploads": ""}, raw_query="uploads")
    upload_id = r.xml().findtext(f"{NS}UploadId")
    assert client.put(b["bucketName"], "big.bin", b"part", query={"uploadId": upload_id, "partNumber": "1"}).status == 200
    assert nc.exists(f"{folder}/.s3-uploads")

    assert nc.api("DELETE", f"/buckets/{b['id']}").status == 200
    assert not nc.exists(f"{folder}/.s3-uploads")
    assert sql("SELECT COUNT(*) AS n FROM oc_s3api_uploads WHERE bucket_id = ?", b["id"]) == [{"n": 0}]


def start_upload(client, bucket, key, data):
    r = client.request("POST", bucket, key, query={"uploads": ""}, raw_query="uploads")
    assert r.status == 200, r.body
    upload_id = r.xml().findtext(f"{NS}UploadId")
    r = client.put(bucket, key, data, query={"uploadId": upload_id, "partNumber": "1"})
    assert r.status == 200, r.body
    return upload_id, r.etag


def complete_body(etag):
    return f"<CompleteMultipartUpload><Part><PartNumber>1</PartNumber><ETag>{etag}</ETag></Part></CompleteMultipartUpload>".encode()


@pytest.fixture
def shared_buckets(nc, nc_bob, env):
    """One folder of admin's, shared with bob, a bucket on it for each."""
    from test_bucket import share_with, unshare
    folder = f"s3t-{env.run_id}-both-{secrets.token_hex(2)}"
    nc.mkcol(folder)
    share_id, target = share_with(nc, folder, nc_bob)
    mine = nc.create_bucket("/" + folder, f"mine-{secrets.token_hex(3)}")
    theirs = nc_bob.create_bucket("/" + target, f"theirs-{secrets.token_hex(3)}")
    k1, k2 = nc.create_key(mine["id"]), nc_bob.create_key(theirs["id"])
    yield (folder, share_id,
           (mine, S3Client(env.endpoint, k1["accessKey"], k1["secretKey"])),
           (theirs, S3Client(env.endpoint, k2["accessKey"], k2["secretKey"])))
    unshare(nc, share_id)
    nc.remove(folder)


def test_pre_write_permission_failure_keeps_compound_etag(shared_buckets, nc, sql):
    """Revoking UPDATE makes PUT fail before a byte is written; the old
    compound ETag must not be replaced by a later plain content hash."""
    _, share_id, _, (theirs, client) = shared_buckets
    key = "compound-" + secrets.token_hex(3)
    payload = b"compound on a share"
    upload_id, part = start_upload(client, theirs["bucketName"], key, payload)
    r = client.request("POST", theirs["bucketName"], key, complete_body(part), query={"uploadId": upload_id})
    assert r.status == 200, r.body
    compound = client.head(theirs["bucketName"], key).etag
    assert compound.endswith('-1"')
    (before,) = sql("SELECT e.file_id, e.etag, e.guard FROM oc_s3api_etags e "
                    "JOIN oc_filecache f ON f.fileid = e.file_id WHERE e.etag = ? AND f.path LIKE ?",
                    compound.strip('"'), "%/" + key)

    r = nc.http("PUT", f"/ocs/v2.php/apps/files_sharing/api/v1/shares/{share_id}", b"permissions=29",
                {"Content-Type": "application/x-www-form-urlencoded"})
    assert r.status == 200, r.body
    try:
        r = client.put(theirs["bucketName"], key, b"must not be written")
        assert r.status == 403, r.body
        assert r.error_code == "AccessDenied"
        (after,) = sql("SELECT file_id, etag, guard FROM oc_s3api_etags WHERE file_id = ?", before["file_id"])
        assert after == before
        assert client.head(theirs["bucketName"], key).etag == compound
        assert client.get(theirs["bucketName"], key).body == payload
    finally:
        nc.http("PUT", f"/ocs/v2.php/apps/files_sharing/api/v1/shares/{share_id}", b"permissions=31",
                {"Content-Type": "application/x-www-form-urlencoded"})


def test_deleting_a_bucket_leaves_other_buckets_uploads_alone(nc, nc_bob, sql, shared_buckets):
    """`.s3-uploads` belongs to the folder, and two users can each have a
    bucket on it. Before the fix the whole scratch folder went with either
    bucket, and the other one's upload ended in InvalidPart."""
    folder, _, (mine, client), (theirs, bob) = shared_buckets
    upload_id, etag = start_upload(client, mine["bucketName"], "obj", b"alice's part")
    start_upload(bob, theirs["bucketName"], "obj", b"bob's part")

    assert nc_bob.api("DELETE", f"/buckets/{theirs['id']}").status == 200
    assert sql("SELECT COUNT(*) AS n FROM oc_s3api_uploads WHERE bucket_id = ?", theirs["id"]) == [{"n": 0}]

    r = client.request("POST", mine["bucketName"], "obj", complete_body(etag), query={"uploadId": upload_id})
    assert r.status == 200, r.body
    assert client.get(mine["bucketName"], "obj").body == b"alice's part"
    assert not nc.exists(f"{folder}/.s3-uploads")


def test_bucket_on_a_read_only_share_can_still_be_deleted(nc, nc_bob, sql, shared_buckets):
    """Its parts cannot be removed any more; that is logged, and the bucket
    goes anyway -- its keys are gone by then."""
    folder, share_id, _, (theirs, bob) = shared_buckets
    start_upload(bob, theirs["bucketName"], "obj", b"bob's part")
    r = nc.http("PUT", f"/ocs/v2.php/apps/files_sharing/api/v1/shares/{share_id}", b"permissions=1",
                {"Content-Type": "application/x-www-form-urlencoded"})
    assert r.status == 200, r.body

    assert nc_bob.api("DELETE", f"/buckets/{theirs['id']}").status == 200
    assert sql("SELECT COUNT(*) AS n FROM oc_s3api_uploads WHERE bucket_id = ?", theirs["id"]) == [{"n": 0}]
    assert theirs["id"] not in [b["id"] for b in nc_bob.api("GET", "/buckets").json()]


# ---- heartbeat: CompleteMultipartUpload that outlasts a proxy ---------------

@pytest.fixture
def heartbeat_always(occ):
    """Heartbeats at every chance instead of every 10 s, so a small upload
    takes the path a large one takes behind a proxy."""
    occ("config:system:set", "s3_api.heartbeat_interval", "--type=integer", "--value=0")
    yield
    occ("config:system:delete", "s3_api.heartbeat_interval")


def complete_raw(s3, bucket, key, upload_id, parts, headers=None):
    body = "".join(f"<Part><PartNumber>{n}</PartNumber><ETag>{e}</ETag></Part>" for n, e in parts)
    body = f"<CompleteMultipartUpload>{body}</CompleteMultipartUpload>".encode()
    return s3.request("POST", bucket, key, body, query={"uploadId": upload_id}, headers=headers)


def test_complete_sends_heartbeats(heartbeat_always, boto, s3, bucket, upload):
    """Issue #4: a proxy cut the connection while a large object was being
    assembled. As on S3, the response starts early with 200 and the XML
    declaration and is kept busy with whitespace until the result is in."""
    key, upload_id = upload
    parts = [os.urandom(5 * MiB), b"tail"]
    etags = [put_part(boto, bucket, key, upload_id, i + 1, p) for i, p in enumerate(parts)]

    r = complete_raw(s3, bucket, key, upload_id, list(zip([1, 2], etags)))
    assert r.status == 200
    assert r.header("x-accel-buffering") == "no"
    assert r.header("content-length") is None
    assert r.body.startswith(b'<?xml version="1.0" encoding="UTF-8"?>\n ')
    head, _, rest = r.body.partition(b"<CompleteMultipartUploadResult")
    assert head.count(b"<?xml") == 1 and head.split(b"?>", 1)[1].strip() == b""
    assert r.xml().findtext(f"{NS}ETag") == compound_etag(parts)
    assert s3.get(bucket, key).body == b"".join(parts)


def test_complete_through_boto_with_heartbeats(heartbeat_always, boto, s3, bucket, upload):
    key, upload_id = upload
    parts = [os.urandom(5 * MiB), b"tail"]
    etags = [put_part(boto, bucket, key, upload_id, i + 1, p) for i, p in enumerate(parts)]
    out = complete(boto, bucket, key, upload_id, list(zip([1, 2], etags)))
    assert out["ETag"] == compound_etag(parts)
    assert s3.get(bucket, key).body == b"".join(parts)


def test_complete_failing_after_heartbeats_reports_in_the_body(heartbeat_always, boto, s3, nc, sql, env, bucket, upload):
    """Once the 200 is out, an error can only go into the body. The SDKs look
    for one there on this call and treat it as the 500 it stands for."""
    key, upload_id = upload
    etag = put_part(boto, bucket, key, upload_id, 1, os.urandom(MiB))

    # Hold the key's object lock, as a conditional writer would: the
    # completion assembles the object, heartbeating, then cannot store it.
    lock = object_lock_key(nc, sql, env.main.folder, key)
    sql("INSERT INTO oc_s3api_locks (lock_key, acquired_at) VALUES (?, ?)", lock, int(time.time()))
    try:
        r = complete_raw(s3, bucket, key, upload_id, [(1, etag)], headers={"If-None-Match": "*"})
        assert r.status == 200
        assert r.body.startswith(b'<?xml version="1.0" encoding="UTF-8"?>\n ')
        assert r.xml().tag == "Error"
        assert r.error_code == "SlowDown"

        with pytest.raises(ClientError) as e:
            boto.complete_multipart_upload(Bucket=bucket, Key=key, UploadId=upload_id,
                                           MultipartUpload={"Parts": [{"PartNumber": 1, "ETag": etag}]},
                                           IfNoneMatch="*")
        assert error_code(e) == "SlowDown"
    finally:
        sql("DELETE FROM oc_s3api_locks WHERE lock_key = ?", lock)

    # Nothing was stored and the upload is still there to complete.
    assert s3.head(bucket, key).status == 404
    complete(boto, bucket, key, upload_id, [(1, etag)])
    assert s3.head(bucket, key).status == 200


def test_complete_failing_early_keeps_its_status(heartbeat_always, boto, s3, bucket, upload):
    """Before the first heartbeat nothing is sent: a failed condition is
    still a plain 412."""
    key, upload_id = upload
    s3.put(bucket, key, b"current")
    etag = put_part(boto, bucket, key, upload_id, 1, b"replacement")
    r = complete_raw(s3, bucket, key, upload_id, [(1, etag)], headers={"If-None-Match": "*"})
    assert r.status == 412
    assert r.error_code == "PreconditionFailed"
    assert r.header("content-length") == str(len(r.body))


def test_complete_heartbeats_while_hashing_the_target(heartbeat_always, boto, s3, nc, env, bucket, upload):
    """`If-Match` on a target without a recorded ETag hashes all of it
    first -- for a large one, as long as storing it. Heartbeats go on
    meanwhile."""
    key, upload_id = upload
    nc.mkdirs(f"{env.main.folder}/{key.rsplit('/', 1)[0]}")
    old = os.urandom(3 * MiB)
    nc.upload(f"{env.main.folder}/{key}", old)
    etag = put_part(boto, bucket, key, upload_id, 1, b"new")

    r = complete_raw(s3, bucket, key, upload_id, [(1, etag)],
                     headers={"If-Match": f'"{hashlib.md5(old).hexdigest()}"'})
    assert r.status == 200
    assert r.body.startswith(b'<?xml version="1.0" encoding="UTF-8"?>\n ')
    assert r.xml().tag == f"{NS}CompleteMultipartUploadResult"
    assert s3.get(bucket, key).body == b"new"


def test_complete_failing_if_match_after_hashing_reports_in_the_body(heartbeat_always, boto, s3, nc, env, bucket, upload):
    """A wrong `If-Match` on a target without a recorded ETag is only known
    once all of it is hashed -- with heartbeats, so the 200 is out and the
    failure goes into its body. The client's retry finds the hash recorded
    and gets a plain 412 before anything is sent."""
    key, upload_id = upload
    nc.mkdirs(f"{env.main.folder}/{key.rsplit('/', 1)[0]}")
    old = os.urandom(3 * MiB)
    nc.upload(f"{env.main.folder}/{key}", old)
    etag = put_part(boto, bucket, key, upload_id, 1, b"new")
    wrong = {"If-Match": f'"{hashlib.md5(b"something else").hexdigest()}"'}

    r = complete_raw(s3, bucket, key, upload_id, [(1, etag)], headers=wrong)
    assert r.status == 200
    assert r.body.startswith(b'<?xml version="1.0" encoding="UTF-8"?>\n ')
    assert r.xml().tag == "Error"
    assert r.error_code == "PreconditionFailed"

    r = complete_raw(s3, bucket, key, upload_id, [(1, etag)], headers=wrong)
    assert r.status == 412
    assert r.error_code == "PreconditionFailed"
    assert r.header("content-length") == str(len(r.body))

    # The target is untouched and the upload still there to complete.
    assert s3.get(bucket, key).body == old
    complete(boto, bucket, key, upload_id, [(1, etag)])
    assert s3.get(bucket, key).body == b"new"


def test_complete_with_heartbeats_cleans_up(heartbeat_always, boto, s3, nc, env, bucket, upload):
    """Once the object is stored, with the 200 long out, the parts go."""
    key, upload_id = upload
    parts = [os.urandom(5 * MiB) for _ in range(3)] + [b"tail"]
    etags = [put_part(boto, bucket, key, upload_id, i + 1, p) for i, p in enumerate(parts)]
    r = complete_raw(s3, bucket, key, upload_id, list(zip(range(1, 5), etags)))
    assert r.status == 200
    assert r.xml().findtext(f"{NS}ETag") == compound_etag(parts)
    assert not nc.exists(f"{env.main.folder}/.s3-uploads/{upload_id}")
    assert s3.get(bucket, key).body == b"".join(parts)


@pytest.mark.parametrize("method", ["PUT", "POST", "DELETE"])
def test_part_number_without_upload_id_is_refused(s3, bucket, prefix, method):
    """Used to fall through to PutObject and replace the object with what
    was meant to be one part of it."""
    key = prefix + "x"
    assert s3.put(bucket, key, b"original").status == 200
    r = s3.request(method, bucket, key, b"part", query={"partNumber": "1"})
    assert r.status == 400
    assert r.error_code == "InvalidRequest"
    assert s3.get(bucket, key).body == b"original"


@pytest.mark.parametrize("method", ["GET", "PUT", "DELETE"])
def test_uploads_with_other_methods_is_refused(s3, bucket, prefix, method):
    key = prefix + "x"
    assert s3.put(bucket, key, b"original").status == 200
    r = s3.request(method, bucket, key, query={"uploads": ""}, raw_query="uploads")
    assert r.status == 400
    assert r.error_code == "InvalidRequest"
    assert s3.get(bucket, key).body == b"original"


@pytest.mark.parametrize("number", ["1abc", " ", "1.0", "-1", "100000"])
def test_complete_with_malformed_part_number(s3, boto, bucket, upload, number):
    """`(int)"1abc"` is 1; the part list has to say what it means."""
    key, upload_id = upload
    etag = put_part(boto, bucket, key, upload_id, 1, b"x")
    r = complete_raw(s3, bucket, key, upload_id, [(number, etag)])
    assert r.status == 400
    assert r.error_code == "MalformedXML"


def test_complete_location_is_url_encoded(boto, bucket, prefix):
    key = prefix + "a b?c#d"
    upload_id = boto.create_multipart_upload(Bucket=bucket, Key=key)["UploadId"]
    etag = put_part(boto, bucket, key, upload_id, 1, b"x")
    out = complete(boto, bucket, key, upload_id, [(1, etag)])
    assert out["Location"].endswith("/" + bucket + "/" + prefix + "a%20b%3Fc%23d")


def test_concurrent_completions_store_the_object_once(boto, s3, bucket, upload):
    """A retry racing the first completion used to assemble a second copy
    and fail half way once the first deleted the parts. Now one wins and
    the other is told to back off or that the upload is gone."""
    key, upload_id = upload
    parts = [os.urandom(5 * MiB), b"tail"]
    etags = [put_part(boto, bucket, key, upload_id, i + 1, p) for i, p in enumerate(parts)]
    with ThreadPoolExecutor(4) as pool:
        results = list(pool.map(lambda _: complete_raw(s3, bucket, key, upload_id, list(zip([1, 2], etags))), range(4)))
    ok = [r for r in results if r.status == 200 and b"<Error>" not in r.body]
    assert len(ok) == 1
    for r in results:
        if r not in ok:
            assert r.error_code in ("SlowDown", "NoSuchUpload"), r.body
    assert s3.get(bucket, key).body == b"".join(parts)


def test_negative_heartbeat_interval_falls_back_to_the_default(occ, boto, s3, bucket, upload):
    """A negative interval acted as 0, a flush per 8 KiB. With the default
    of 10 s a small completion is answered in one piece."""
    occ("config:system:set", "s3_api.heartbeat_interval", "--type=integer", "--value=-1")
    try:
        key, upload_id = upload
        etag = put_part(boto, bucket, key, upload_id, 1, b"tail")
        r = complete_raw(s3, bucket, key, upload_id, [(1, etag)])
        assert r.status == 200
        assert r.header("content-length") is not None
        assert not r.body.startswith(b'<?xml version="1.0" encoding="UTF-8"?>\n ')
    finally:
        occ("config:system:delete", "s3_api.heartbeat_interval")


def test_part_without_an_md5_etag_is_refused(boto, s3, sql, bucket, upload):
    """A part that could not be read when it was hashed carries Nextcloud's
    etag instead of an MD5; that was a 500 from hex2bin()."""
    key, upload_id = upload
    data = os.urandom(64)
    etag = put_part(boto, bucket, key, upload_id, 1, data)
    sql("UPDATE oc_s3api_etags SET etag = ? WHERE etag = ?", "6750a1b2c3d4e", etag.strip('"'))
    r = complete_raw(s3, bucket, key, upload_id, [(1, '"6750a1b2c3d4e"')])
    assert r.status == 400
    assert r.error_code == "InvalidPart"
    assert b"could not be read" in r.body
