//go:build softwaretpm && cgo

package ekservice

import (
	"context"
	"crypto/ed25519"
	"crypto/rand"
	"encoding/base64"
	"encoding/json"
	"net/http/httptest"
	"os"
	"os/exec"
	"regexp"
	"runtime"
	"testing"
	"time"
)

type panelReply struct {
	Ready   bool
	Account int
	Status  int
	Body    struct {
		Code string
		Data struct {
			Message     string
			ChallengeID string `json:"challenge_id"`
			DeviceID    string `json:"device_id"`
			State       string
		}
	}
}

func TestSoftwareTPMToLaravelPanel(t *testing.T) {
	fixture := os.Getenv("XV2B_EK_PANEL_FIXTURE")
	if fixture == "" {
		t.Skip("set XV2B_EK_PANEL_FIXTURE to isolated DeviceTrustEkPanelPipe.php")
	}
	ctx, cancel := context.WithTimeout(context.Background(), 2*time.Minute)
	defer cancel()
	args := []string{fixture}
	if runtime.GOOS == "windows" {
		args = []string{"-d", "extension=com_dotnet", fixture}
	}
	cmd := exec.CommandContext(ctx, "php", args...)
	stdin, err := cmd.StdinPipe()
	must(t, err)
	stdout, err := cmd.StdoutPipe()
	must(t, err)
	cmd.Stderr = os.Stderr
	must(t, cmd.Start())
	defer func() {
		stdin.Close()
		if err := cmd.Wait(); err != nil {
			t.Error("PHP fixture exit", err)
		}
	}()
	write, read := json.NewEncoder(stdin), json.NewDecoder(stdout)
	call := func(fields map[string]any) panelReply {
		t.Helper()
		must(t, write.Encode(fields))
		var result panelReply
		must(t, read.Decode(&result))
		return result
	}
	op := func(name string, body map[string]any) panelReply {
		return call(map[string]any{"op": name, "body": body})
	}
	root := newCA(t, "Synthetic EK root", nil)
	service, publicIssuer := newService(t, root)
	service.site = "fixture.example"
	attestor := httptest.NewTLSServer(service)
	defer attestor.Close()
	initial, first, err := ed25519.GenerateKey(rand.Reader)
	must(t, err)
	if got := call(map[string]any{"op": "init", "site": service.site, "issuer": []byte(publicIssuer), "public_key": []byte(initial)}); !got.Ready || got.Account != 1 {
		t.Fatal("panel initialization failed")
	}
	bind := func(chip *testTPM, key ed25519.PrivateKey, want int, state string) string {
		t.Helper()
		public := []byte(key.Public().(ed25519.PublicKey))
		req := map[string]any{"public_key": public, "provider": Provider}
		c := op("challenge", req)
		if c.Status != 200 {
			t.Fatalf("panel challenge returned %d %s", c.Status, c.Body.Code)
		}
		msg := c.Body.Data.Message
		proof, _, _ := chip.prove(t, attestor, msg)
		req["challenge_id"] = c.Body.Data.ChallengeID
		req["subject"] = proof.Subject
		req["attestor_signature"] = proof.AttestorSignature
		req["signature"] = base64.StdEncoding.EncodeToString(ed25519.Sign(key, []byte(msg+"\n"+proof.Subject)))
		r := op("bind", req)
		if r.Status != want || r.Body.Data.State != state {
			t.Fatalf("panel bind returned %d %s %s; want %d %s", r.Status, r.Body.Code, r.Body.Data.State, want, state)
		}
		if want == 200 && op("bind", req).Status != 409 {
			t.Fatal("panel accepted consumed challenge")
		}
		return r.Body.Data.DeviceID
	}
	replacementKey, replacement, err := ed25519.GenerateKey(rand.Reader)
	must(t, err)
	t.Run("full_single_seat_same_EK_new_install", func(t *testing.T) {
		chip := openChip(t, root)
		defer chip.chip.Close()
		old := bind(chip, first, 200, "registered")
		restored := bind(chip, replacement, 200, "recovered")
		if !regexp.MustCompile(`^DVE_[a-f0-9]{64}$`).MatchString(old) || old != restored {
			t.Fatal("recovered DVE differs")
		}
		retired := op("config_challenge", map[string]any{"public_key": []byte(initial)})
		if retired.Status != 403 || retired.Body.Code != "hardware_holder_superseded" {
			t.Fatalf("old install rights: %d %s", retired.Status, retired.Body.Code)
		}
		active := op("config_challenge", map[string]any{"public_key": []byte(replacementKey)})
		if active.Status != 200 {
			t.Fatalf("current install rights: %d %s", active.Status, active.Body.Code)
		}
	})
	t.Run("different_EK_full_seat", func(t *testing.T) {
		chip := openChip(t, root)
		defer chip.chip.Close()
		_, other, err := ed25519.GenerateKey(rand.Reader)
		must(t, err)
		bind(chip, other, 403, "")
	})
}
