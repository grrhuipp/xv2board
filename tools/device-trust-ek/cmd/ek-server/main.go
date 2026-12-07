// ek-server is a separate, opt-in HTTPS attestor for XV2B hardware/bind.
package main

import (
	"bytes"
	"crypto/ed25519"
	"crypto/tls"
	"crypto/x509"
	"encoding/pem"
	"errors"
	"flag"
	"fmt"
	"net/http"
	"os"
	"time"

	"xv2b/device-trust-ek/ekservice"
)

func certificates(path string) ([]*x509.Certificate, error) {
	buf, err := os.ReadFile(path)
	if err != nil {
		return nil, errors.New("cannot read manufacturer CA file")
	}
	var certs []*x509.Certificate
	for len(bytes.TrimSpace(buf)) > 0 {
		buf = bytes.TrimSpace(buf)
		if !bytes.HasPrefix(buf, []byte("-----BEGIN CERTIFICATE-----")) {
			return nil, errors.New("unexpected CA file format")
		}
		block, rest := pem.Decode(buf)
		if block == nil || block.Type != "CERTIFICATE" {
			return nil, errors.New("expected PEM certificate")
		}
		c, err := x509.ParseCertificate(block.Bytes)
		if err != nil {
			return nil, errors.New("invalid CA certificate")
		}
		certs = append(certs, c)
		buf = rest
	}
	if len(certs) == 0 {
		return nil, errors.New("empty CA bundle")
	}
	return certs, nil
}

func secret(path string) ([]byte, error) {
	v, err := os.ReadFile(path)
	if err != nil || len(v) != 32 {
		return nil, errors.New("secret file must contain 32 raw bytes")
	}
	return v, nil
}

func run() error {
	var site, listen, rootsFile, intermediatesFile, subjectFile, signerFile, certFile, keyFile string
	flag.StringVar(&listen, "listen", "127.0.0.1:9443", "HTTPS listener")
	flag.StringVar(&site, "site", "", "panel hardware site_id")
	flag.StringVar(&rootsFile, "ek-roots", "", "pinned TPM manufacturer EK root CA PEM bundle")
	flag.StringVar(&intermediatesFile, "ek-intermediates", "", "optional offline manufacturer intermediate CA PEM bundle")
	flag.StringVar(&subjectFile, "subject-key", "", "site pseudonym HMAC key file (32 raw bytes)")
	flag.StringVar(&signerFile, "signer-seed", "", "Ed25519 issuer seed file (32 raw bytes)")
	flag.StringVar(&certFile, "tls-cert", "", "HTTPS certificate PEM")
	flag.StringVar(&keyFile, "tls-key", "", "HTTPS private key PEM")
	flag.Parse()
	if flag.NArg() != 0 || certFile == "" || keyFile == "" {
		return errors.New("HTTPS certificate and key are required")
	}
	roots, err := certificates(rootsFile)
	if err != nil {
		return err
	}
	var intermediates []*x509.Certificate
	if intermediatesFile != "" {
		intermediates, err = certificates(intermediatesFile)
		if err != nil {
			return err
		}
	}
	seed, err := secret(signerFile)
	if err != nil {
		return err
	}
	defer clear(seed)
	key, err := secret(subjectFile)
	if err != nil {
		return err
	}
	defer clear(key)
	handler, err := ekservice.New(ekservice.Config{Site: site, Signer: ed25519.NewKeyFromSeed(seed), SubjectKey: key, Roots: roots, Intermediates: intermediates})
	if err != nil {
		return err
	}
	server := http.Server{Addr: listen, Handler: handler,
		TLSConfig: &tls.Config{MinVersion: tls.VersionTLS12}, ReadHeaderTimeout: 5 * time.Second,
		ReadTimeout: 12 * time.Second, WriteTimeout: 15 * time.Second, IdleTimeout: 30 * time.Second, MaxHeaderBytes: 16 << 10}
	return server.ListenAndServeTLS(certFile, keyFile)
}
func main() {
	if err := run(); err != nil {
		fmt.Fprintln(os.Stderr, err)
		os.Exit(1)
	}
}
