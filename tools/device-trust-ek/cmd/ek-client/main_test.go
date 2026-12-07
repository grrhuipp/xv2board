package main

import (
	"bytes"
	"context"
	"encoding/base64"
	"encoding/json"
	"errors"
	"net/http"
	"net/http/httptest"
	"strconv"
	"strings"
	"testing"
	"time"

	"xv2b/device-trust-ek/ekservice"
)

func appRequest(origin string, now time.Time) input {
	return input{Site: "test", Bridge: origin, Message: strings.Join([]string{"XV2B-DVE-BIND-V1", "test", ekservice.Provider, "1", strings.Repeat("1", 64), strings.Repeat("2", 64), strconv.FormatInt(now.Unix()+100, 10)}, "\n")}
}

func TestInputAndOrigin(t *testing.T) {
	now := time.Now()
	for _, origin := range []string{"http://example.test", "https://example.test/", "https://test@example.test", "https://example.test?", "https://example.test#x", "https://example.test/../foo", ""} {
		if validOrigin(origin) {
			t.Errorf("accepted %q", origin)
		}
	}
	in := appRequest("https://test.example:443", now)
	if _, err := validate(in, in.Site, in.Bridge, now); err != nil {
		t.Fatal(err)
	}
	for _, change := range []func(*input){
		func(in *input) { in.Bridge = "https://other.example" },
		func(in *input) { in.Site = "other" },
		func(in *input) { in.Message = strings.Replace(in.Message, "\n1\n", "\n01\n", 1) },
		func(in *input) { in.Message = strings.Replace(in.Message, ekservice.Provider, "other", 1) },
		func(in *input) { in.Message += "\n" },
	} {
		bad := in
		change(&bad)
		if _, err := validate(bad, in.Site, in.Bridge, now); !errors.Is(err, invalidRequest) {
			t.Fatal("accepted modified request")
		}
	}
	if _, err := validate(in, in.Site, in.Bridge, now.Add(101*time.Second)); err == nil {
		t.Fatal("accepted expired message")
	}
	if _, err := validate(in, in.Site, in.Bridge, now.Add(-21*time.Second)); err == nil {
		t.Fatal("accepted distant expiry")
	}
	if _, err := validate(in, "", "", now); !errors.Is(err, unavailable) {
		t.Fatal("unconfigured build accepted input")
	}
	var v input
	for _, s := range []string{`{"unknown":1}`, `{}{}`, strings.Repeat(" ", 2049) + "{}"} {
		if decodeJSON(strings.NewReader(s), 2048, &v) == nil {
			t.Fatal("accepted invalid JSON input")
		}
	}
}

type fakeTPM struct{ activated, closed bool }

func (d *fakeTPM) startRequest(m string) ekservice.StartRequest {
	return ekservice.StartRequest{Message: m, EKCert: []byte{1}}
}
func (d *fakeTPM) activate(credential, secret []byte) ([]byte, error) {
	d.activated = true
	return bytes.Repeat([]byte{7}, 32), nil
}
func (d *fakeTPM) close() { d.closed = true }

func TestPinnedTLSExchange(t *testing.T) {
	ticket := strings.Repeat("a", 64)
	signature := base64.StdEncoding.EncodeToString(make([]byte, 64))
	calls := 0
	srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		calls++
		w.Header().Set("Content-Type", "application/json")
		switch r.URL.Path {
		case ekservice.StartPath:
			var req ekservice.StartRequest
			if err := json.NewDecoder(r.Body).Decode(&req); err != nil || len(req.EKCert) != 1 || req.Message == "" {
				t.Error("invalid start")
			}
			json.NewEncoder(w).Encode(ekservice.StartResponse{Ticket: ticket, Credential: []byte{0, 1, 1}, Secret: []byte{0, 1, 2}})
		case ekservice.FinishPath:
			var req ekservice.FinishRequest
			if err := json.NewDecoder(r.Body).Decode(&req); err != nil || req.Ticket != ticket || !bytes.Equal(req.Activation, bytes.Repeat([]byte{7}, 32)) {
				t.Error("invalid finish")
			}
			json.NewEncoder(w).Encode(ekservice.FinishResponse{Subject: ticket, AttestorSignature: signature})
		default:
			t.Error("unexpected endpoint")
		}
	}))
	defer srv.Close()
	in := appRequest(srv.URL, time.Now())
	dev := new(fakeTPM)
	open := func() (deviceSession, error) { return dev, nil }
	result, err := attestDevice(context.Background(), in, in.Site, in.Bridge, srv.Client(), open)
	if err != nil || result.Subject != ticket || !dev.activated || !dev.closed || calls != 2 {
		t.Fatalf("exchange incomplete: err=%v", err)
	}
	otherClient := bridgeClient()
	defer otherClient.CloseIdleConnections()
	if _, err := attestDevice(context.Background(), in, in.Site, in.Bridge, otherClient, open); !errors.Is(err, unavailable) {
		t.Fatal("untrusted server accepted")
	}
	if calls != 2 {
		t.Fatal("certificate data reached untrusted server")
	}
}

func TestRedirectAndMalformedChallenge(t *testing.T) {
	targetCalls := 0
	target := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) { targetCalls++ }))
	defer target.Close()
	for _, tc := range []struct {
		name     string
		status   int
		response string
		err      error
	}{
		{"redirect", 307, "", unavailable}, {"maintenance", 503, "", unavailable}, {"reject", 403, "", rejected},
		{"oversize", 200, strings.Repeat("a", 8193), rejected}, {"wrong size", 200, `{"ticket":"` + strings.Repeat("1", 64) + `","credential":"AAA=","secret":"AAA="}`, rejected},
	} {
		t.Run(tc.name, func(t *testing.T) {
			srv := httptest.NewTLSServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
				w.Header().Set("Content-Type", "application/json")
				w.Header().Set("Location", target.URL)
				w.WriteHeader(tc.status)
				w.Write([]byte(tc.response))
			}))
			defer srv.Close()
			client := srv.Client()
			client.CheckRedirect = bridgeClient().CheckRedirect
			in := appRequest(srv.URL, time.Now())
			dev := new(fakeTPM)
			_, err := attestDevice(context.Background(), in, in.Site, in.Bridge, client, func() (deviceSession, error) { return dev, nil })
			if !errors.Is(err, tc.err) || dev.activated || !dev.closed {
				t.Fatalf("err=%v", err)
			}
		})
	}
	if targetCalls != 0 {
		t.Fatal("redirect leaked request")
	}
}
