package main

import (
	"bytes"
	"testing"
)

func TestDecodeBinding(t *testing.T) {
	wire := []byte{0, 2, 1, 2, 0, 1, 3, 0, 1, 4, 1, 2, 3, 4, 5, 6, 7, 8}
	got, err := decodeBinding(wire)
	if err != nil || !bytes.Equal(got.Public, []byte{1, 2}) || !bytes.Equal(got.CreateData, []byte{3}) || !bytes.Equal(got.CreateAttestation, []byte{4}) || len(got.CreateSignature) != 8 {
		t.Fatal("invalid decoded TPM fields")
	}
	for i := 0; i < len(wire); i++ {
		if _, err := decodeBinding(wire[:i]); err == nil {
			t.Fatalf("accepted truncated binding of length %d", i)
		}
	}
	if _, err := decodeBinding([]byte{0xff, 0xff, 1}); err == nil {
		t.Fatal("accepted excessive length")
	}
}
