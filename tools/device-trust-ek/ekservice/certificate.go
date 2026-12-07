package ekservice

import (
	"bytes"
	"crypto/rsa"
	"crypto/x509"
	"crypto/x509/pkix"
	"encoding/asn1"
	"errors"
	"regexp"
	"slices"
	"time"

	"github.com/google/go-attestation/oid"
)

var invalidEK = errors.New("unsupported endorsement certificate")
var manufacturerID = regexp.MustCompile(`^id:[0-9a-fA-F]{8}$`)

// Only a TCG directoryName is supported. Go does not validate this GeneralName
// type. Requiring that it be the entire SAN avoids dropping unrelated critical claims.
func hasTPMDirectoryName(der []byte) bool {
	var names []asn1.RawValue
	rest, err := asn1.Unmarshal(der, &names)
	if err != nil || len(rest) != 0 || len(names) != 1 {
		return false
	}
	name := names[0]
	if name.Class != asn1.ClassContextSpecific || name.Tag != 4 || !name.IsCompound {
		return false
	}
	var rdns pkix.RDNSequence
	rest, err = asn1.Unmarshal(name.Bytes, &rdns)
	if err != nil || len(rest) != 0 {
		return false
	}
	var got uint8
	for _, set := range rdns {
		for _, a := range set {
			var bit uint8
			switch {
			case a.Type.Equal(oid.TPMManufacturer):
				bit = 1
			case a.Type.Equal(oid.TPMModel):
				bit = 2
			case a.Type.Equal(oid.TPMVersion):
				bit = 4
			default:
				continue
			}
			val, ok := a.Value.(string)
			if !ok || val == "" || len(val) > 256 || got&bit != 0 {
				return false
			}
			if bit == 1 && !manufacturerID.MatchString(val) {
				return false
			}
			got |= bit
		}
	}
	return got == 7
}

func hasEKOID(cert *x509.Certificate) bool {
	return slices.ContainsFunc(cert.UnknownExtKeyUsage, func(o asn1.ObjectIdentifier) bool { return o.Equal(oid.EKCertificate) })
}

func permissibleIssuerEKU(cert *x509.Certificate) bool {
	if len(cert.ExtKeyUsage)+len(cert.UnknownExtKeyUsage) == 0 {
		return true
	}
	return hasEKOID(cert) || slices.Contains(cert.ExtKeyUsage, x509.ExtKeyUsageAny)
}

func (s *Service) verifyEK(der []byte, supplied [][]byte, now time.Time) (*rsa.PublicKey, error) {
	if len(der) == 0 || len(der) > 16384 || len(supplied) > 4 {
		return nil, invalidEK
	}
	cert, err := x509.ParseCertificate(der)
	if err != nil || cert.Version != 3 || cert.IsCA || !cert.BasicConstraintsValid || cert.SerialNumber.Sign() <= 0 ||
		cert.KeyUsage != x509.KeyUsageKeyEncipherment || !hasEKOID(cert) || len(cert.ExtKeyUsage) > 0 {
		return nil, invalidEK
	}
	pub, ok := cert.PublicKey.(*rsa.PublicKey)
	if !ok || pub.N.BitLen() != 2048 || pub.E != 65537 {
		return nil, invalidEK
	}
	sanOK, usageCritical := false, false
	for _, ext := range cert.Extensions {
		if ext.Id.Equal(oid.SubjectAltName) {
			sanOK = hasTPMDirectoryName(ext.Value) && (ext.Critical || !bytes.Equal(cert.RawSubject, []byte{0x30, 0}))
		}
		if ext.Id.Equal(asn1.ObjectIdentifier{2, 5, 29, 15}) {
			usageCritical = ext.Critical
		}
	}
	if !sanOK || !usageCritical {
		return nil, invalidEK
	}
	cert.UnhandledCriticalExtensions = slices.DeleteFunc(cert.UnhandledCriticalExtensions, func(o asn1.ObjectIdentifier) bool { return o.Equal(oid.SubjectAltName) })
	intermediates := s.intermediates.Clone()
	for _, raw := range supplied {
		if len(raw) == 0 || len(raw) > 16384 {
			return nil, invalidEK
		}
		ca, err := x509.ParseCertificate(raw)
		if err != nil || !ca.IsCA {
			return nil, invalidEK
		}
		intermediates.AddCert(ca)
	}
	// Go has no built-in EK-purpose constant. Verify the dedicated pinned
	// path, then apply EK purpose to all CAs of the accepted path.
	chains, err := cert.Verify(x509.VerifyOptions{Roots: s.roots, Intermediates: intermediates, CurrentTime: now, KeyUsages: []x509.ExtKeyUsage{x509.ExtKeyUsageAny}})
	if err != nil {
		return nil, invalidEK
	}
	for _, chain := range chains {
		if len(chain) > 1 && !slices.ContainsFunc(chain[1:], func(c *x509.Certificate) bool { return !permissibleIssuerEKU(c) }) {
			return pub, nil
		}
	}
	return nil, invalidEK
}
