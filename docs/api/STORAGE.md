# Private storage ownership / ملكية الملفات الخاصة

Signed URLs are issued only for explicitly configured owner-scoped namespaces. The initial namespace is `recitations/{owner_id}/...`; the canonical path owner must equal the authorized owner. Only `private` and `s3_private` disks are permitted. Unknown namespaces fail closed. The client must never infer authorization from a file name. Upload writers must enforce the server-owned namespace and owner ID. Download verifies the signature, expiry and owner binding again, including for pre-existing links.

لا يصدر النظام رابطا موقعا إلا لملف ضمن المسار الخاص بالمالك المخول وعلى وحدة تخزين خاصة. ترفض الروابط التي لا تحتوي على معرف المالك الصحيح. يجب إضافة أي مسارات جديدة فقط بعد تأكيد قواعد ملكية الملفات في منطق رفع الملفات.

This is an interim namespace-based safeguard, not a full asset registry. A future server-owned asset table and upload lifecycle should replace client-supplied paths.

Private downloads are sent as attachments with `application/octet-stream`, `X-Content-Type-Options: nosniff`, `Cache-Control: private, no-store`, and `X-Robots-Tag: noindex, nofollow, noarchive`. This prevents trusting client-supplied file extensions or object MIME metadata for browser rendering. It does not replace upload MIME validation, malware scanning, a retention schedule, or a verified S3-compatible deployment. Those remain required before USYD-71 can close; retention periods must follow approved purpose/consent policy.

يتم إرسال الملفات الخاصة كمرفقات دون عرض المحتوى داخل المتصفح أو السماح بتخزينه مؤقتاً. لا يغني ذلك عن فحص الملفات عند الرفع وسياسة الاحتفاظ المعتمدة.


## Upload safety boundary (USYD-71)

`App\Platform\Storage\Application\UploadSafetyGate` is a framework-independent pre-persistence guard. The writer must enforce authentication, owner namespace, a server-owned per-purpose byte limit and MIME allowlist **before reading or allocating the upload**, then pass the exact bounded bytes to the guard. Persist those same bytes only after the guard returns a detected MIME type. Never use the client MIME or extension as proof of type. The guard is not a complete file-format parser; specific upload use cases must validate content structure as appropriate.

The `MalwareScanner` port accepts those exact bytes and returns `Clean`, `Infected` or `Unavailable`. All non-clean results and scanner exceptions reject the upload. The infrastructure binding now uses ClamAV through a shell-free, bounded subprocess with stdin. Missing scanner, errors and timeouts fail closed; no success-by-default binding exists. Do not expose an upload route or persist user files before ownership authorization, localized error mapping, use-case-specific upload writer tests and production scanner signature freshness are in place. The upload gate unit tests use synthetic bytes and scanner test doubles. A separate CI test invokes the actual ClamAV engine with an isolated synthetic signature database, not production signature coverage.

Stable internal rejection reasons: `upload_size_invalid`, `upload_content_type_denied`, `upload_malware_detected`, `upload_scan_unavailable`. A future HTTP boundary must map these to localized, non-revealing problem details without returning scanner diagnostics or file bytes. No public endpoint or OpenAPI operation is introduced here.

### Retention and S3 deployment — conditional owner decision, 2026-11-26

AWS private S3 is the selected infrastructure direction. The project owner accepted proposed retention of lesson recordings (30 days), AI audio (7 days), and security logs (90 days), **subject to legal/DPO approval**. These categories and durations do not authorize processing, automatic deletion, or applying one TTL to every private object. Recording and AI audio collection remain off by default; require purpose-specific explicit consent and approval. Security-log retention belongs to the logging lifecycle, not a blanket S3 object lifecycle.

The official Flysystem AWS adapter is installed with a Composer-generated lockfile. CI requires real round trips against a loopback SeaweedFS instance, denied anonymous reads and actual ClamAV engine checks. Before production: verify AWS bucket/IAM/encryption and object ownership settings (including ACL compatibility), region, signature freshness/updates, bounded upload writer and consent enforcement; obtain legal/DPO retention sign-off and document lifecycle exclusions and legal holds. No production AWS credentials, bucket, lifecycle rules or feature flags changed. The S3-compatible CI service is not proof of AWS account readiness.


### Local verification and production boundary

Run on an isolated environment only: `composer install`; `composer validate --strict`; `USAYD_REQUIRE_S3_TESTS=1 USAYD_REQUIRE_CLAMAV_TESTS=1 USAYD_REQUIRE_REDIS_TESTS=1 php artisan test`. The S3 test requires SeaweedFS on loopback port 9000 using disposable CI fixture credentials defined in the test; it creates and removes its own unique bucket. ClamAV tests require `/usr/bin/clamscan` and use an isolated synthetic signature database. CI starts/stops SeaweedFS and installs the ClamAV engine; no production resources are contacted.

Configure `AWS_PRIVATE_BUCKET` explicitly; there is no fallback to the generic/public bucket. Use workload IAM credentials and block all public access; leave endpoint override unset on AWS. Default S3 region is only a configuration fallback, not the approved data-residency region. Confirm actual AWS bucket ownership/ACL policy compatibility and encryption before enabling any uploader. Production ClamAV must have an up-to-date, trusted signature database maintained outside the request process. The adapter is intended for bounded workloads, not large unbounded recordings.


## Owner-approved shared-bucket prefix configuration — 2026-12-06

Owner reports AWS account available, bucket `usayd-academy` in `eu-central-1`, public access blocked, IAM users `usayd-staging-s3` and `usayd-production-s3`. These are reported settings, not verified AWS state. Separate physical buckets remain the preferred production isolation; for this owner-selected shared bucket, use `AWS_PRIVATE_PREFIX=staging/` on staging and `AWS_PRIVATE_PREFIX=production/` on production. Never use a blank root with these shared-bucket principals. The logical owner namespace remains `recitations/{owner_id}/...`; do not prepend the environment in application paths. The adapter root alone is NOT an authorization boundary. Each IAM principal must be independently constrained to its own object prefix, including bucket listing condition, with no other policy or ACL granting access to the opposite prefix. Test both positive access and denial across environments; verify Block Public Access, object ownership, encryption and ACL compatibility. Do not perform destructive lifecycle changes or real data uploads yet. No keys in Git or Jira. Rotate any credentials shared in chat before use; prefer workload identity. Owner retains deployment responsibility. This PR verifies adapter prefix behavior against disposable S3, not actual AWS IAM policy. Retention signoff and production scanner verification remain required.


## Read-only staging IAM listing probe

After rotating disclosed keys and deploying the approved staging configuration, run `php artisan usayd:verify-staging-storage` on staging only. It checks exact owner-approved bucket/region/root, debug off, native AWS endpoint, then requests at most one listing result (never printed) for staging, production and bucket root. It requires staging listing success and explicit AWS AccessDenied (403) for the other two requests. Other errors fail closed. No object writes/deletes, no production identity, no contents or keys printed. A passing result proves only listing scope; actual object read/write/delete policy isolation, public block, encryption, scanner freshness and approved retention still need independent evidence. Never widen IAM just to pass this probe. CI tests mock responses, not live AWS.


### Explicit synthetic object round-trip (staging only)

Run `php artisan usayd:verify-staging-storage --object-roundtrip` only after owner authorization and the listing probe passes. It conditionally creates a random staging/_verification/ object with a constant non-personal test string, reads that exact key, checks returned server-side encryption, and requests cleanup of that object (specific version if AWS returns a version ID). Never touches production objects, never creates a public object or changes bucket policies. If cleanup fails, an authorized administrator must inspect only the synthetic namespace privately. A network failure may leave a synthetic object or version; a successful delete response is not a lifecycle or backup-erasure proof. Keep least privilege; for versioned buckets, use a narrow cleanup policy or an approved administrator, not broader production permissions. Cross-prefix object authorization requires independently verified IAM policy simulation/review for both identities and any bucket/SCP/KMS restrictions. Public access block and legally approved retention still require separate evidence. No automatic retention deletion is introduced.
