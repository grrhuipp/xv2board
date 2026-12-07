package ekservice

import (
	"bytes"
	"crypto/ed25519"
	"crypto/hmac"
	"crypto/rand"
	"crypto/sha256"
	"crypto/subtle"
	"crypto/x509"
	"encoding/base64"
	"encoding/binary"
	"encoding/hex"
	"encoding/json"
	"errors"
	"io"
	"net/http"
	"regexp"
	"strconv"
	"strings"
	"sync"
	"time"

	"github.com/google/go-attestation/attest"
	"github.com/google/go-tpm/legacy/tpm2"
)

const maxTickets = 1024

var siteName = regexp.MustCompile(`^[A-Za-z0-9][A-Za-z0-9._-]{0,127}$`)
var hexID = regexp.MustCompile(`^[0-9a-f]{64}$`)
var invalid = errors.New("proof unavailable")
var full = errors.New("busy")

type Config struct {
	Site          string
	SubjectKey    []byte
	Signer        ed25519.PrivateKey
	Roots         []*x509.Certificate
	Intermediates []*x509.Certificate
}

type pending struct {
	message, subject string
	digest           [32]byte
	expires          time.Time
	timer            *time.Timer
}

// Pending state is private to this service process, bounded and discarded on restart.
type Service struct {
	site                 string
	subjectKey           []byte
	signer               ed25519.PrivateKey
	roots, intermediates *x509.CertPool
	now                  func() time.Time
	slots                chan struct{}
	mu                   sync.Mutex
	tickets              map[string]pending
}

func New(cfg Config) (*Service, error) {
	if !siteName.MatchString(cfg.Site) || len(cfg.SubjectKey) != 32 || len(cfg.Signer) != ed25519.PrivateKeySize ||
		bytes.Equal(cfg.SubjectKey, make([]byte, 32)) || bytes.Equal(cfg.Signer[:32], make([]byte, 32)) ||
		bytes.Equal(cfg.SubjectKey, cfg.Signer[:32]) || !bytes.Equal(cfg.Signer, ed25519.NewKeyFromSeed(cfg.Signer[:32])) || len(cfg.Roots) == 0 {
		return nil, errors.New("invalid site, key or root configuration")
	}
	s := &Service{site: cfg.Site, subjectKey: bytes.Clone(cfg.SubjectKey), signer: bytes.Clone(cfg.Signer),
		now: time.Now, slots: make(chan struct{}, 16), tickets: make(map[string]pending), roots: x509.NewCertPool(), intermediates: x509.NewCertPool()}
	for _, root := range cfg.Roots {
		if root == nil || !root.IsCA || root.KeyUsage&x509.KeyUsageCertSign == 0 || !bytes.Equal(root.RawIssuer, root.RawSubject) || root.CheckSignatureFrom(root) != nil {
			return nil, errors.New("invalid pinned manufacturer root")
		}
		s.roots.AddCert(root)
	}
	for _, ca := range cfg.Intermediates {
		if ca == nil || !ca.IsCA || ca.KeyUsage&x509.KeyUsageCertSign == 0 {
			return nil, errors.New("invalid manufacturer intermediate")
		}
		s.intermediates.AddCert(ca)
	}
	return s, nil
}

func (s *Service) expiry(message string, now time.Time) (time.Time, error) {
	if len(message) > 400 {
		return time.Time{}, invalid
	}
	f := strings.Split(message, "\n")
	if len(f) != 7 || f[0] != "XV2B-DVE-BIND-V1" || f[1] != s.site || f[2] != Provider || !hexID.MatchString(f[4]) || !hexID.MatchString(f[5]) {
		return time.Time{}, invalid
	}
	account, err := strconv.ParseInt(f[3], 10, 64)
	if err != nil || account <= 0 || strconv.FormatInt(account, 10) != f[3] {
		return time.Time{}, invalid
	}
	ts, err := strconv.ParseInt(f[6], 10, 64)
	if err != nil || strconv.FormatInt(ts, 10) != f[6] || ts <= now.Unix() || ts > now.Unix()+135 {
		return time.Time{}, invalid
	}
	return time.Unix(ts, 0), nil
}

func eligibleAK(a AKParameters) bool {
	for _, v := range [][]byte{a.Public, a.CreateData, a.CreateAttestation, a.CreateSignature} {
		if len(v) < 4 || len(v) > 4096 {
			return false
		}
	}
	// Gate the specific supported template and hash before passing untrusted
	// TPM structures into the generic multi-algorithm attestation verifier.
	pub, err := tpm2.DecodePublic(a.Public)
	if err != nil || pub.Type != tpm2.AlgRSA || pub.NameAlg != tpm2.AlgSHA256 ||
		pub.Attributes&tpm2.FlagSign == 0 || pub.Attributes&tpm2.FlagDecrypt != 0 {
		return false
	}
	rsa := pub.RSAParameters
	if rsa == nil || rsa.KeyBits != 2048 || rsa.Exponent() != 65537 || rsa.Modulus().BitLen() != 2048 ||
		rsa.Sign == nil || rsa.Sign.Alg != tpm2.AlgRSASSA || rsa.Sign.Hash != tpm2.AlgSHA256 {
		return false
	}
	canonical, err := pub.Encode()
	if err != nil || !bytes.Equal(a.Public, canonical) || len(a.CreateSignature) != 262 ||
		binary.BigEndian.Uint16(a.CreateSignature[:2]) != uint16(tpm2.AlgRSASSA) ||
		binary.BigEndian.Uint16(a.CreateSignature[2:4]) != uint16(tpm2.AlgSHA256) ||
		binary.BigEndian.Uint16(a.CreateSignature[4:6]) != 256 {
		return false
	}
	return true
}

func (s *Service) start(req StartRequest) (StartResponse, error) {
	now := s.now()
	expires, err := s.expiry(req.Message, now)
	if err != nil || !eligibleAK(req.AK) {
		return StartResponse{}, invalid
	}
	pub, err := s.verifyEK(req.EKCert, req.Intermediates, now)
	if err != nil {
		return StartResponse{}, invalid
	}
	params := attest.ActivationParameters{EK: pub, AK: attest.AttestationParameters{Public: req.AK.Public, CreateData: req.AK.CreateData, CreateAttestation: req.AK.CreateAttestation, CreateSignature: req.AK.CreateSignature}}
	plain, credential, err := params.Generate()
	if err != nil {
		return StartResponse{}, invalid
	}
	defer clear(plain)
	mac := hmac.New(sha256.New, s.subjectKey)
	io.WriteString(mac, "XV2B-EK-SUBJECT-V1\n"+s.site+"\n"+Provider+"\n")
	// Canonical RSA public key, independent of EK certificate renewal or AK.
	mac.Write(x509.MarshalPKCS1PublicKey(pub))
	subject := hex.EncodeToString(mac.Sum(nil))
	var id [32]byte
	rand.Read(id[:])
	ticket := hex.EncodeToString(id[:])
	s.mu.Lock()
	defer s.mu.Unlock()
	now = s.now()
	if !expires.After(now) {
		return StartResponse{}, invalid
	}
	if len(s.tickets) >= maxTickets {
		return StartResponse{}, full
	}
	if limit := now.Add(90 * time.Second); expires.After(limit) {
		expires = limit
	}
	// Remove identifiers even when the service receives no further traffic.
	timer := time.AfterFunc(expires.Sub(now), func() {
		s.mu.Lock()
		delete(s.tickets, ticket)
		s.mu.Unlock()
	})
	s.tickets[ticket] = pending{req.Message, subject, sha256.Sum256(plain), expires, timer}
	return StartResponse{ticket, credential.Credential, credential.Secret}, nil
}

func (s *Service) finish(req FinishRequest) (FinishResponse, error) {
	if !hexID.MatchString(req.Ticket) {
		return FinishResponse{}, invalid
	}
	s.mu.Lock()
	p, found := s.tickets[req.Ticket]
	delete(s.tickets, req.Ticket)
	if p.timer != nil {
		p.timer.Stop()
	}
	s.mu.Unlock()
	digest := sha256.Sum256(req.Activation)
	if !found || !p.expires.After(s.now()) || len(req.Activation) != 32 || subtle.ConstantTimeCompare(digest[:], p.digest[:]) != 1 {
		return FinishResponse{}, invalid
	}
	signature := ed25519.Sign(s.signer, []byte(p.message+"\n"+p.subject))
	return FinishResponse{p.subject, base64.StdEncoding.EncodeToString(signature)}, nil
}

func decode(w http.ResponseWriter, r *http.Request, dst any) error {
	d := json.NewDecoder(http.MaxBytesReader(w, r.Body, 120<<10))
	d.DisallowUnknownFields()
	if err := d.Decode(dst); err != nil {
		return invalid
	}
	if d.Decode(&struct{}{}) != io.EOF {
		return invalid
	}
	return nil
}

func (s *Service) ServeHTTP(w http.ResponseWriter, r *http.Request) {
	w.Header().Set("Cache-Control", "no-store")
	w.Header().Set("X-Content-Type-Options", "nosniff")
	if r.TLS == nil {
		http.Error(w, "TLS required", http.StatusForbidden)
		return
	}
	if r.Method != http.MethodPost {
		w.Header().Set("Allow", "POST")
		http.Error(w, "method unavailable", 405)
		return
	}
	if r.URL.RawQuery != "" {
		http.Error(w, "invalid request", 400)
		return
	}
	var out any
	var err error
	switch r.URL.Path {
	case StartPath:
		select {
		case s.slots <- struct{}{}:
			defer func() { <-s.slots }()
		default:
			http.Error(w, "busy", 429)
			return
		}
		var req StartRequest
		if decode(w, r, &req) != nil {
			http.Error(w, "invalid request", 400)
			return
		}
		out, err = s.start(req)
	case FinishPath:
		var req FinishRequest
		if decode(w, r, &req) != nil {
			http.Error(w, "invalid request", 400)
			return
		}
		out, err = s.finish(req)
	default:
		http.NotFound(w, r)
		return
	}
	if errors.Is(err, full) {
		http.Error(w, "busy", 429)
		return
	}
	if err != nil {
		http.Error(w, "proof unavailable", 403)
		return
	}
	w.Header().Set("Content-Type", "application/json")
	_ = json.NewEncoder(w).Encode(out)
}
