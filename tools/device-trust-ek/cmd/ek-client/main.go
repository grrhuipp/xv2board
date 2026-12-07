// Command ek-client accepts one App challenge on stdin. The HTTPS destination
// and site are fixed when building the per-brand executable.
package main

import (
	"bytes"
	"context"
	"crypto/ed25519"
	"crypto/tls"
	"encoding/base64"
	"encoding/binary"
	"encoding/json"
	"errors"
	"io"
	"mime"
	"net"
	"net/http"
	"net/url"
	"os"
	"regexp"
	"strconv"
	"strings"
	"time"

	"xv2b/device-trust-ek/ekservice"
)

var siteID, bridgeOrigin string

var (
	hexID          = regexp.MustCompile(`^[0-9a-f]{64}$`)
	validSite      = regexp.MustCompile(`^[a-zA-Z0-9][a-zA-Z0-9._-]{0,127}$`)
	invalidRequest = errors.New("invalid_request")
	unavailable    = errors.New("bridge_unavailable")
	rejected       = errors.New("attestation_rejected")
	unsupported    = errors.New("hardware_unsupported")
)

type input struct {
	Message string `json:"message"`
	Site    string `json:"site_id"`
	Bridge  string `json:"bridge_url"`
}

type deviceSession interface {
	startRequest(message string) ekservice.StartRequest
	activate(credential, secret []byte) ([]byte, error)
	close()
}

func decodeJSON(reader io.Reader, limit int64, dst any) error {
	data, err := io.ReadAll(io.LimitReader(reader, limit+1))
	if err != nil || int64(len(data)) > limit {
		return invalidRequest
	}
	dec := json.NewDecoder(bytes.NewReader(data))
	dec.DisallowUnknownFields()
	if err := dec.Decode(dst); err != nil {
		return invalidRequest
	}
	if dec.Decode(new(json.RawMessage)) != io.EOF {
		return invalidRequest
	}
	return nil
}

func validOrigin(s string) bool {
	u, err := url.Parse(s)
	return err == nil && len(s) <= 512 && u.Scheme == "https" && u.Hostname() != "" &&
		u.User == nil && u.RawQuery == "" && !u.ForceQuery && u.Fragment == "" &&
		u.Path == "" && s == "https://"+u.Host
}

func validate(in input, site, origin string, now time.Time) (time.Time, error) {
	if !validOrigin(origin) || !validSite.MatchString(site) {
		return time.Time{}, unavailable
	}
	if in.Site != site || in.Bridge != origin {
		return time.Time{}, invalidRequest
	}
	f := strings.Split(in.Message, "\n")
	if len(f) != 7 || f[0] != "XV2B-DVE-BIND-V1" || f[1] != site || f[2] != ekservice.Provider ||
		!hexID.MatchString(f[4]) || !hexID.MatchString(f[5]) {
		return time.Time{}, invalidRequest
	}
	account, err := strconv.ParseInt(f[3], 10, 64)
	if err != nil || account <= 0 || strconv.FormatInt(account, 10) != f[3] {
		return time.Time{}, invalidRequest
	}
	expiry, err := strconv.ParseInt(f[6], 10, 64)
	if err != nil || strconv.FormatInt(expiry, 10) != f[6] || expiry <= now.Unix() || expiry > now.Unix()+120 {
		return time.Time{}, invalidRequest
	}
	return time.Unix(expiry, 0), nil
}

func bridgeClient() *http.Client {
	transport := &http.Transport{
		TLSClientConfig:     &tls.Config{MinVersion: tls.VersionTLS12},
		DialContext:         (&net.Dialer{Timeout: 4 * time.Second}).DialContext,
		TLSHandshakeTimeout: 5 * time.Second, ResponseHeaderTimeout: 6 * time.Second,
		MaxResponseHeaderBytes: 8 << 10, DisableCompression: true, DisableKeepAlives: true,
	}
	return &http.Client{Transport: transport,
		CheckRedirect: func(*http.Request, []*http.Request) error { return http.ErrUseLastResponse }}
}

func post(ctx context.Context, client *http.Client, endpoint string, payload, result any) error {
	data, err := json.Marshal(payload)
	if err != nil || len(data) > 64<<10 {
		return rejected
	}
	req, err := http.NewRequestWithContext(ctx, http.MethodPost, endpoint, bytes.NewReader(data))
	if err != nil {
		return unavailable
	}
	req.Header.Set("Content-Type", "application/json")
	req.Header.Set("Accept", "application/json")
	resp, err := client.Do(req)
	if err != nil {
		return unavailable
	}
	defer resp.Body.Close()
	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		if resp.StatusCode >= 400 && resp.StatusCode < 500 && resp.StatusCode != 408 && resp.StatusCode != 429 {
			return rejected
		}
		return unavailable
	}
	media, _, err := mime.ParseMediaType(resp.Header.Get("Content-Type"))
	if err != nil || media != "application/json" || decodeJSON(resp.Body, 8192, result) != nil {
		return rejected
	}
	return nil
}

func tpm2b(data []byte) bool {
	return len(data) > 2 && len(data) <= 2048 && int(binary.BigEndian.Uint16(data[:2])) == len(data)-2
}

func attestDevice(ctx context.Context, in input, site, origin string, client *http.Client, open func() (deviceSession, error)) (ekservice.FinishResponse, error) {
	var proof ekservice.FinishResponse
	expires, err := validate(in, site, origin, time.Now())
	if err != nil {
		return proof, err
	}
	ctx, cancel := context.WithDeadline(ctx, expires)
	defer cancel()
	device, err := open()
	if err != nil {
		return proof, unsupported
	}
	defer device.close()
	var challenge ekservice.StartResponse
	if err = post(ctx, client, origin+ekservice.StartPath, device.startRequest(in.Message), &challenge); err != nil {
		return proof, err
	}
	if !hexID.MatchString(challenge.Ticket) || !tpm2b(challenge.Secret) || !tpm2b(challenge.Credential) {
		return proof, rejected
	}
	activation, err := device.activate(challenge.Credential, challenge.Secret)
	if err != nil || len(activation) != 32 {
		return proof, rejected
	}
	defer clear(activation)
	req := ekservice.FinishRequest{Ticket: challenge.Ticket, Activation: activation}
	if err = post(ctx, client, origin+ekservice.FinishPath, req, &proof); err != nil {
		return ekservice.FinishResponse{}, err
	}
	sig, err := base64.StdEncoding.Strict().DecodeString(proof.AttestorSignature)
	if err != nil || len(sig) != ed25519.SignatureSize || base64.StdEncoding.EncodeToString(sig) != proof.AttestorSignature || !hexID.MatchString(proof.Subject) {
		return ekservice.FinishResponse{}, rejected
	}
	return proof, nil
}

func run(args []string, stdin io.Reader) (any, int) {
	if len(args) == 1 && args[0] == "--probe" {
		stage := localProbe()
		if stage != "" {
			return map[string]any{"supported": false, "stage": stage}, 1
		}
		return map[string]any{"supported": true, "stage": "local_activation"}, 0
	}
	var in input
	if len(args) != 0 || decodeJSON(stdin, 2048, &in) != nil {
		return map[string]string{"error": invalidRequest.Error()}, 1
	}
	ctx, cancel := context.WithTimeout(context.Background(), 20*time.Second)
	defer cancel()
	client := bridgeClient()
	defer client.CloseIdleConnections()
	proof, err := attestDevice(ctx, in, siteID, bridgeOrigin, client, openDevice)
	if err != nil {
		return map[string]string{"error": err.Error()}, 1
	}
	return proof, 0
}

func main() {
	// A native provider call can block independently of HTTP cancellation.
	// The process owns only unnamed handles; Windows releases them on exit.
	type outcome struct {
		value any
		code  int
	}
	done := make(chan outcome, 1)
	go func() { value, code := run(os.Args[1:], os.Stdin); done <- outcome{value, code} }()
	var result outcome
	select {
	case result = <-done:
	case <-time.After(25 * time.Second):
		result = outcome{map[string]string{"error": unavailable.Error()}, 2}
	}
	if json.NewEncoder(os.Stdout).Encode(result.value) != nil {
		os.Exit(2)
	}
	os.Exit(result.code)
}
