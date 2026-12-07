//go:build softwaretpm && cgo

package ekservice

import (
	"bytes"
	"crypto/ed25519"
	"crypto/x509"
	"encoding/base64"
	"io"
	"net/http/httptest"
	"strings"
	"testing"
	"time"

	"github.com/google/go-tpm-tools/simulator"
	legacy "github.com/google/go-tpm/legacy/tpm2"
	modern "github.com/google/go-tpm/tpm2"
	"github.com/google/go-tpm/tpmutil"
)

type testTPM struct {
	chip    *simulator.Simulator
	srk, ek tpmutil.Handle
	cert    []byte
}

func openChip(t *testing.T, ca issuer) *testTPM {
	t.Helper()
	chip, err := simulator.Get()
	must(t, err)
	ekTemplate, err := legacy.DecodePublic(modern.Marshal(modern.RSAEKTemplate))
	must(t, err)
	ek, pub, err := legacy.CreatePrimary(chip, legacy.HandleEndorsement, legacy.PCRSelection{}, "", "", ekTemplate)
	must(t, err)
	srkTemplate, err := legacy.DecodePublic(modern.Marshal(modern.RSASRKTemplate))
	must(t, err)
	srk, _, err := legacy.CreatePrimary(chip, legacy.HandleOwner, legacy.PCRSelection{}, "", "", srkTemplate)
	must(t, err)
	return &testTPM{chip, srk, ek, issueEK(t, ca, pub, nil)}
}
func (ch *testTPM) newAK(t *testing.T) (tpmutil.Handle, AKParameters) {
	t.Helper()
	scheme := legacy.SigScheme{Alg: legacy.AlgRSASSA, Hash: legacy.AlgSHA256}
	template := legacy.Public{Type: legacy.AlgRSA, NameAlg: legacy.AlgSHA256, Attributes: legacy.FlagSignerDefault | legacy.FlagNoDA, RSAParameters: &legacy.RSAParams{Sign: &scheme, KeyBits: 2048}}
	priv, pub, creation, h, ticket, err := legacy.CreateKey(ch.chip, ch.srk, legacy.PCRSelection{}, "", "", template)
	must(t, err)
	ak, _, err := legacy.Load(ch.chip, ch.srk, "", pub, priv)
	must(t, err)
	evidence, sig, err := legacy.CertifyCreation(ch.chip, "", ak, ak, nil, h, scheme, ticket)
	must(t, err)
	return ak, AKParameters{pub, creation, evidence, sig}
}
func (ch *testTPM) activate(t *testing.T, ak tpmutil.Handle, start StartResponse) ([]byte, error) {
	t.Helper()
	policy, _, err := legacy.StartAuthSession(ch.chip, legacy.HandleNull, legacy.HandleNull, make([]byte, 16), nil, legacy.SessionPolicy, legacy.AlgNull, legacy.AlgSHA256)
	must(t, err)
	defer legacy.FlushContext(ch.chip, policy)
	pw := legacy.AuthCommand{Session: legacy.HandlePasswordSession, Attributes: legacy.AttrContinueSession}
	_, _, err = legacy.PolicySecret(ch.chip, legacy.HandleEndorsement, pw, policy, nil, nil, nil, 0)
	must(t, err)
	if len(start.Credential) < 2 || len(start.Secret) < 2 {
		return nil, io.ErrUnexpectedEOF
	}
	return legacy.ActivateCredentialUsingAuth(ch.chip, []legacy.AuthCommand{pw, {Session: policy, Attributes: legacy.AttrContinueSession}}, ak, ch.ek, start.Credential[2:], start.Secret[2:])
}
func (ch *testTPM) prove(t *testing.T, ts *httptest.Server, msg string) (FinishResponse, StartResponse, []byte) {
	t.Helper()
	ak, params := ch.newAK(t)
	defer legacy.FlushContext(ch.chip, ak)
	var challenge StartResponse
	if status := post(t, ts, StartPath, StartRequest{Message: msg, EKCert: ch.cert, AK: params}, &challenge); status != 200 {
		t.Fatalf("start returned %d", status)
	}
	activation, err := ch.activate(t, ak, challenge)
	must(t, err)
	var proof FinishResponse
	if status := post(t, ts, FinishPath, FinishRequest{challenge.Ticket, activation}, &proof); status != 200 {
		t.Fatalf("finish returned %d", status)
	}
	if status := post(t, ts, FinishPath, FinishRequest{challenge.Ticket, activation}, nil); status != 403 {
		t.Fatal("replay accepted")
	}
	return proof, challenge, params.Public
}
func TestSoftwareTPMRecovery(t *testing.T) {
	root := newCA(t, "Synthetic EK root", nil)
	s, pub := newService(t, root)
	ts := httptest.NewTLSServer(s)
	defer ts.Close()
	now := time.Now()
	var old, renewed, different FinishResponse
	var captured StartResponse
	var firstAK []byte
	t.Run("same_EK_new_AK_and_install", func(t *testing.T) {
		chip := openChip(t, root)
		defer chip.chip.Close()
		old, captured, firstAK = chip.prove(t, ts, message(now, "1", "a"))
		original, err := x509.ParseCertificate(chip.cert)
		must(t, err)
		chip.cert = issueEK(t, root, original.PublicKey, func(c *x509.Certificate) { c.SerialNumber.SetInt64(8) })
		secondMsg := message(now, "2", "b")
		var secondAK []byte
		renewed, _, secondAK = chip.prove(t, ts, secondMsg)
		if bytes.Equal(firstAK, secondAK) || old.Subject != renewed.Subject {
			t.Fatal("same EK identity failed across independent AKs")
		}
		sig, err := base64.StdEncoding.DecodeString(renewed.AttestorSignature)
		must(t, err)
		if !ed25519.Verify(pub, []byte(secondMsg+"\n"+renewed.Subject), sig) {
			t.Fatal("panel transcript not signed")
		}
		otherSite, err := New(Config{Site: "another-site", SubjectKey: s.subjectKey, Signer: s.signer, Roots: []*x509.Certificate{root.cert}})
		must(t, err)
		otherTLS := httptest.NewTLSServer(otherSite)
		defer otherTLS.Close()
		otherProof, _, _ := chip.prove(t, otherTLS, strings.Replace(secondMsg, "test-site", "another-site", 1))
		if otherProof.Subject == renewed.Subject {
			t.Fatal("site change did not separate the subject")
		}
		ak, params := chip.newAK(t)
		defer legacy.FlushContext(chip.chip, ak)
		if _, err := chip.activate(t, ak, captured); err == nil {
			t.Fatal("wrong AK activated captured challenge")
		}
		params.CreateSignature[len(params.CreateSignature)-1] ^= 1
		if status := post(t, ts, StartPath, StartRequest{Message: secondMsg, EKCert: chip.cert, AK: params}, nil); status != 403 {
			t.Fatal("altered creation signature accepted")
		}
	})
	t.Run("different_EK", func(t *testing.T) {
		chip := openChip(t, root)
		defer chip.chip.Close()
		different, _, _ = chip.prove(t, ts, message(now, "3", "c"))
		if old.Subject == different.Subject {
			t.Fatal("different EK recovered old identity")
		}
		ak, _ := chip.newAK(t)
		defer legacy.FlushContext(chip.chip, ak)
		if _, err := chip.activate(t, ak, captured); err == nil {
			t.Fatal("different TPM activated old credential")
		}
	})
	if len(old.Subject) != 64 || len(renewed.Subject) != 64 || len(different.Subject) != 64 {
		t.Fatal("missing result")
	}
}
