# Windows TPM EK attestor

The optional `windows_tpm_ek_v1` service issues hardware attestations for the XV2B device pilot. Start it independently after configuring the panel and the client. No dependency on this process is added to the existing authentication path.

A Windows client sends the panel's short-lived challenge, the RSA endorsement certificate and the creation evidence of a fresh restricted TPM attestation key over HTTPS. The service verifies the certificate chain and constructs a TPM credential bound to that attestation key and the certified endorsement key using [go-attestation](https://pkg.go.dev/github.com/google/go-attestation/attest#ActivationParameters.Generate). A successful TPM2_ActivateCredential on the client recovers a random 32-byte challenge. The verifier accepts it only once and signs the panel's exact message plus LF plus the verified subject with Ed25519. The holder independently signs that same transcript with the current installation's private key. The panel consumes the nonce and enforces account, device slot and previous-holder rules.

The subject is lower-case hexadecimal HMAC-SHA256 over the bytes `"XV2B-EK-SUBJECT-V1\n" + site + "\nwindows_tpm_ek_v1\n"` followed by the canonical DER PKCS#1 RSA EK public key. With a stable TPM endorsement key, site and subject secret, the result survives loss of all previous OS and application keys. A motherboard replacement, a change to the TPM endorsement seed, or loss of the subject secret can cause a different identity. A cloned virtual TPM with the same certified EK, or a live relay to a cooperating TPM, cannot be distinguished by credential activation alone. This provider makes no PCR, geographic or application-integrity claim.

## Setup

Build with `go build ./cmd/ek-server`. Obtain the TPM manufacturer's dedicated EK roots and applicable intermediates via a trusted administrator channel. The service accepts PEM files and never downloads AIA issuer URLs, certificates, OCSP or CRLs. Curate and remove distrusted issuers before enabling the provider. The current profile does not check individual certificate revocation status. All TLS/issuer/subject secrets belong on the service host. Keep separate cryptographically random, backed-up 32-byte files for the Ed25519 issuer seed and HMAC subject key. Supply only the corresponding Ed25519 public key, as standard padded base64, in the panel provider map. Keep the panel's own DVE identity secret separate.

```text
ek-server -site fixture.example -listen 127.0.0.1:9443 -tls-cert https-chain.pem -tls-key https-key.pem -ek-roots manufacturer-ek-roots.pem -ek-intermediates manufacturer-ek-intermediates.pem -signer-seed issuer-seed.bin -subject-key site-subject.bin
```

Use a TLS endpoint dedicated to this site. Upstream logging, tracing and proxy configuration must not store request or response bodies. The service keeps only the panel message, site subject, activation digest and expiry in a bounded in-memory table. Tickets expire after 90 seconds or earlier at panel challenge expiry. They are consumed on the first correctly addressed finish attempt, including a wrong secret. An in-flight request interrupted by reboot or routing to another worker should start a fresh exchange. A single instance or sticky routing is required.

The supported subset comprises RSA-2048 EKs and restricted, fixed TPM/parent, TPM-generated RSA-2048 RSASSA/SHA-256 AKs. The EK must chain to an explicitly configured manufacturer root, permit key encipherment, contain the TCG EK purpose OID `2.23.133.8.1` and carry the TCG manufacturer/model/version in SAN directoryName. This pilot deliberately requires the EK purpose even though TCG permits the extension to be absent. Missing EK certificates, incompatible profiles and unavailable TPMs cannot yield a recovery proof. This applies even when the user's machine has a TPM. See the [TCG EK Credential Profile](https://www.trustedcomputinggroup.org/resources/documents/http-trustedcomputinggroup-org-wp-content-uploads-tcg-ek-credential-profile).

## Wire

POST JSON over TLS, using standard padded base64 for the binary fields. `POST /v1/windows-tpm-ek/start` accepts `message`, `ek_cert` (leaf DER), optional `intermediates` (array of DER) and `ak` with `public`, `create_data`, `create_attestation`, `create_signature`. Those four structures are the inner TPMT_PUBLIC, TPMS_CREATION_DATA, TPMS_ATTEST and TPMT_SIGNATURE, without outer length prefixes. The response contains a 64-hex `ticket`, `credential` (TPM2B_ID_OBJECT) and `secret` (TPM2B_ENCRYPTED_SECRET). Both TPM2B fields include the 2-byte size; neither is the plaintext activation.

`POST /v1/windows-tpm-ek/finish` accepts `ticket` and `activation` (the 32 recovered bytes). Success returns `subject` and `attestor_signature` for the panel. The service returns 400 for malformed requests, 403 for failed proofs or TLS, and 429 at capacity. It never returns an EK, AK, serial or manufacturer identifier to the panel.

## Acceptance

Run `go test ./ekservice` for profile, transcript, TLS and concurrency tests. Run `CGO_ENABLED=1 go test -count=1 -tags softwaretpm -v ./ekservice` with a C toolchain and OpenSSL development headers/library to exercise the Microsoft reference software TPM included in google/go-tpm-tools. Set `XV2B_EK_PANEL_FIXTURE` to the absolute path of `tests/Integration/DeviceTrustEkPanelPipe.php` to include the real Laravel HTTP kernel and isolated in-memory SQLite. The fixture requires PHP dependencies from the panel checkout. Windows uses the existing com_dotnet extension.

The simulator creates a real TPM command sequence and freshly generated test-only CA, EK certificate and install keypairs. It checks independent AKs, a second simulated TPM, a copied credential, signature verification, a full single-seat account, retired-install rejection and the identical DVE after rebind. Physical Windows TPM and OEM chain acceptance is a separate check. The production server has no simulator endpoint or synthetic trust anchor.
