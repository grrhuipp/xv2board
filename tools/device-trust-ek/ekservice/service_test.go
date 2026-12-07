package ekservice

import (
	"bytes"
	"crypto/ed25519"
	"crypto/rand"
	"crypto/rsa"
	"crypto/sha256"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/asn1"
	"encoding/base64"
	"encoding/json"
	"fmt"
	"math/big"
	"net/http"
	"net/http/httptest"
	"strings"
	"sync/atomic"
	"testing"
	"time"

	"github.com/google/go-attestation/oid"
)

type issuer struct {
	cert *x509.Certificate
	key  ed25519.PrivateKey
}

func must(t *testing.T, err error) {
	t.Helper()
	if err != nil {
		t.Fatal(err)
	}
}
func newCA(t *testing.T, name string, parent *issuer) issuer {
	t.Helper()
	pub, key, err := ed25519.GenerateKey(rand.Reader)
	must(t, err)
	ca := &x509.Certificate{Subject: pkix.Name{CommonName: name}, SerialNumber: big.NewInt(1), IsCA: true, BasicConstraintsValid: true,
		KeyUsage: x509.KeyUsageCertSign, NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(time.Hour)}
	p := issuer{ca, key}
	if parent != nil {
		p = *parent
	}
	der, err := x509.CreateCertificate(rand.Reader, ca, p.cert, pub, p.key)
	must(t, err)
	parsed, err := x509.ParseCertificate(der)
	must(t, err)
	return issuer{parsed, key}
}
func issueEK(t *testing.T, ca issuer, pub any, alter func(*x509.Certificate)) []byte {
	t.Helper()
	attrs := pkix.RDNSequence{
		{{Type: oid.TPMManufacturer, Value: "id:54455354"}},
		{{Type: oid.TPMModel, Value: "Synthetic TPM"}},
		{{Type: oid.TPMVersion, Value: "id:00000001"}},
	}
	dn, err := asn1.Marshal(attrs)
	must(t, err)
	san, err := asn1.Marshal([]asn1.RawValue{{Class: asn1.ClassContextSpecific, Tag: 4, IsCompound: true, Bytes: dn}})
	must(t, err)
	leaf := &x509.Certificate{SerialNumber: big.NewInt(7), NotBefore: time.Now().Add(-time.Hour), NotAfter: time.Now().Add(time.Hour),
		KeyUsage: x509.KeyUsageKeyEncipherment, BasicConstraintsValid: true, UnknownExtKeyUsage: []asn1.ObjectIdentifier{oid.EKCertificate},
		ExtraExtensions: []pkix.Extension{{Id: oid.SubjectAltName, Critical: true, Value: san}}}
	if alter != nil {
		alter(leaf)
	}
	der, err := x509.CreateCertificate(rand.Reader, leaf, ca.cert, pub, ca.key)
	must(t, err)
	return der
}
func newService(t *testing.T, root issuer) (*Service, ed25519.PublicKey) {
	t.Helper()
	pub, signer, err := ed25519.GenerateKey(rand.Reader)
	must(t, err)
	key := make([]byte, 32)
	rand.Read(key)
	s, err := New(Config{Site: "test-site", SubjectKey: key, Signer: signer, Roots: []*x509.Certificate{root.cert}})
	must(t, err)
	return s, pub
}
func message(now time.Time, install, nonce string) string {
	return fmt.Sprintf("XV2B-DVE-BIND-V1\ntest-site\n%s\n2\n%s\n%s\n%d", Provider, strings.Repeat(install, 64), strings.Repeat(nonce, 64), now.Unix()+120)
}
func TestManufacturerPathAndProfile(t *testing.T) {
	root := newCA(t, "Synthetic EK root", nil)
	sub := newCA(t, "Synthetic EK subordinate", &root)
	other := newCA(t, "Untrusted synthetic root", nil)
	s, _ := newService(t, root)
	key, err := rsa.GenerateKey(rand.Reader, 2048)
	must(t, err)
	pub := &key.PublicKey
	chain := [][]byte{sub.cert.Raw}
	good := issueEK(t, sub, pub, nil)
	_, err = s.verifyEK(good, chain, time.Now())
	must(t, err)
	for _, tc := range []struct {
		name  string
		der   []byte
		chain [][]byte
	}{
		{"missing_intermediate", good, nil}, {"missing_certificate", nil, chain}, {"untrusted_root", issueEK(t, other, pub, nil), [][]byte{other.cert.Raw}},
		{"wrong_usage", issueEK(t, sub, pub, func(c *x509.Certificate) { c.KeyUsage = x509.KeyUsageDigitalSignature }), chain},
		{"missing_ek_purpose", issueEK(t, sub, pub, func(c *x509.Certificate) { c.UnknownExtKeyUsage = nil }), chain},
		{"no_tpm_san", issueEK(t, sub, pub, func(c *x509.Certificate) { c.ExtraExtensions = nil }), chain},
		{"unknown_critical", issueEK(t, sub, pub, func(c *x509.Certificate) {
			c.ExtraExtensions = append(c.ExtraExtensions, pkix.Extension{Id: []int{1, 2, 3, 4}, Critical: true, Value: []byte{5, 0}})
		}), chain},
		{"expired", issueEK(t, sub, pub, func(c *x509.Certificate) { c.NotAfter = time.Now().Add(-time.Minute) }), chain},
	} {
		t.Run(tc.name, func(t *testing.T) {
			if _, err := s.verifyEK(tc.der, tc.chain, time.Now()); err == nil {
				t.Fatal("accepted rejected EK profile")
			}
		})
	}
}
func TestTranscriptAndConcurrentFinish(t *testing.T) {
	root := newCA(t, "Synthetic EK root", nil)
	s, pub := newService(t, root)
	now := time.Now()
	msg := message(now, "a", "b")
	if _, err := s.expiry(msg, now); err != nil {
		t.Fatal(err)
	}
	for _, bad := range []string{msg + "\n", strings.Replace(msg, "test-site", "other-site", 1), strings.Replace(msg, Provider, "another", 1),
		strings.Replace(msg, "\n2\n", "\n02\n", 1), strings.ReplaceAll(msg, "\n", "\r\n"), message(now.Add(-2*time.Minute), "a", "b"), message(now.Add(time.Minute), "a", "b")} {
		if _, err := s.expiry(bad, now); err == nil {
			t.Fatal("invalid challenge accepted")
		}
	}
	secret := make([]byte, 32)
	rand.Read(secret)
	id := strings.Repeat("c", 64)
	p := pending{message: msg, subject: strings.Repeat("d", 64), digest: sha256.Sum256(secret), expires: now.Add(time.Second * 15)}
	s.tickets[id] = p
	var successes atomic.Int32
	done := make(chan bool, 16)
	for i := 0; i < 16; i++ {
		go func() {
			defer func() { done <- true }()
			proof, err := s.finish(FinishRequest{id, secret})
			if err != nil {
				return
			}
			sig, e := base64.StdEncoding.DecodeString(proof.AttestorSignature)
			if e != nil || !ed25519.Verify(pub, []byte(msg+"\n"+proof.Subject), sig) {
				t.Error("invalid attestor signature")
			}
			if ed25519.Verify(pub, []byte(message(now, "f", "b")+"\n"+proof.Subject), sig) {
				t.Error("signature moved between installs")
			}
			successes.Add(1)
		}()
	}
	for i := 0; i < 16; i++ {
		<-done
	}
	if successes.Load() != 1 {
		t.Fatal("ticket issued more or less than once")
	}
	s.tickets[id] = p
	if _, err := s.finish(FinishRequest{id, make([]byte, 32)}); err == nil {
		t.Fatal("wrong activation accepted")
	}
	if _, err := s.finish(FinishRequest{id, secret}); err == nil {
		t.Fatal("wrong activation did not consume ticket")
	}
	p.expires = now
	s.tickets[id] = p
	if _, err := s.finish(FinishRequest{id, secret}); err == nil {
		t.Fatal("expired ticket accepted")
	}
}

func post(t *testing.T, ts *httptest.Server, path string, input, output any) int {
	t.Helper()
	body, err := json.Marshal(input)
	must(t, err)
	res, err := ts.Client().Post(ts.URL+path, "application/json", bytes.NewReader(body))
	must(t, err)
	defer res.Body.Close()
	if output != nil && res.StatusCode == 200 {
		must(t, json.NewDecoder(res.Body).Decode(output))
	}
	return res.StatusCode
}
func TestTLSAndStrictRequest(t *testing.T) {
	root := newCA(t, "Synthetic EK root", nil)
	s, _ := newService(t, root)
	plain := httptest.NewServer(s)
	defer plain.Close()
	if status := post(t, plain, StartPath, StartRequest{}, nil); status != http.StatusForbidden {
		t.Fatal(status)
	}
	tls := httptest.NewTLSServer(s)
	defer tls.Close()
	if status := post(t, tls, FinishPath, map[string]any{"message": "unbound-message"}, nil); status != 400 {
		t.Fatal(status)
	}
	if status := post(t, tls, StartPath, StartRequest{}, nil); status != 403 {
		t.Fatal(status)
	}
}
