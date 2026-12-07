//go:build windows

package main

import (
	"bytes"
	"crypto/rsa"
	"crypto/subtle"
	"crypto/x509"
	"encoding/binary"
	"errors"
	"fmt"
	"io"
	"syscall"
	"unsafe"

	"github.com/google/go-attestation/attest"
	"github.com/google/go-tpm/legacy/tpm2"
	"golang.org/x/sys/windows"
	"xv2b/device-trust-ek/ekservice"
)

var (
	ncrypt       = windows.NewLazySystemDLL("ncrypt.dll")
	openProvider = ncrypt.NewProc("NCryptOpenStorageProvider")
	createKey    = ncrypt.NewProc("NCryptCreatePersistedKey")
	finalizeKey  = ncrypt.NewProc("NCryptFinalizeKey")
	freeObject   = ncrypt.NewProc("NCryptFreeObject")
	getProperty  = ncrypt.NewProc("NCryptGetProperty")
	setProperty  = ncrypt.NewProc("NCryptSetProperty")
)

const silent = 0x40 // NCRYPT_SILENT_FLAG

// Only constant SDK strings reach this function.
func wide(s string) *uint16 { return windows.StringToUTF16Ptr(s) }

type pcpSession struct {
	provider, key uintptr
	cert          *x509.Certificate
	params        ekservice.AKParameters
}

func (d *pcpSession) close() {
	if d.key != 0 {
		freeObject.Call(d.key)
		d.key = 0
	}
	if d.provider != 0 {
		freeObject.Call(d.provider)
		d.provider = 0
	}
}

func (d *pcpSession) startRequest(message string) ekservice.StartRequest {
	return ekservice.StartRequest{Message: message, EKCert: d.cert.Raw, AK: d.params}
}

func stageErr(stage string, status uintptr) error {
	// A public stage name and Windows status only. Never include key data.
	return fmt.Errorf("%s_%08x", stage, uint32(status))
}

func property(handle uintptr, name string) ([]byte, error) {
	prop := wide(name)
	var size uint32
	code, _, _ := getProperty.Call(handle, uintptr(unsafe.Pointer(prop)), 0, 0, uintptr(unsafe.Pointer(&size)), silent)
	if code != 0 {
		return nil, stageErr("read_"+name, code)
	}
	if size == 0 || size > 32<<10 {
		return nil, errors.New("unexpected_property_size")
	}
	data := make([]byte, size)
	code, _, _ = getProperty.Call(handle, uintptr(unsafe.Pointer(prop)), uintptr(unsafe.Pointer(&data[0])), uintptr(len(data)), uintptr(unsafe.Pointer(&size)), silent)
	if code != 0 {
		return nil, stageErr("read_"+name, code)
	}
	if size == 0 || size > uint32(len(data)) {
		return nil, errors.New("unexpected_property_size")
	}
	return data[:size], nil
}

func setDWORD(handle uintptr, prop string, value uint32) error {
	code, _, _ := setProperty.Call(handle, uintptr(unsafe.Pointer(wide(prop))), uintptr(unsafe.Pointer(&value)), 4, silent)
	if code != 0 {
		return stageErr("set_"+prop, code)
	}
	return nil
}

// Read only the RSA EK certificate from the local PCP/NV store. Do not
// chase certificate URLs or request manufacturer certificates over the network.
func rsaEKCert(provider uintptr) (*x509.Certificate, error) {
	var store windows.Handle
	var size uint32
	code, _, _ := getProperty.Call(provider, uintptr(unsafe.Pointer(wide("PCP_RSA_EKNVCERT"))),
		uintptr(unsafe.Pointer(&store)), unsafe.Sizeof(store), uintptr(unsafe.Pointer(&size)), silent)
	if code != 0 {
		return nil, stageErr("rsa_ek_certificate_store", code)
	}
	if store == 0 {
		return nil, errors.New("rsa_ek_certificate_missing")
	}
	defer windows.CertCloseStore(store, 0)
	var cur *windows.CertContext
	// The enumerator frees its previous context on every call.
	defer func() {
		if cur != nil {
			windows.CertFreeCertificateContext(cur)
		}
	}()
	for i := 0; i < 16; i++ {
		next, err := windows.CertEnumCertificatesInStore(store, cur)
		cur = next
		if err != nil {
			if errors.Is(err, syscall.Errno(windows.CRYPT_E_NOT_FOUND)) {
				break
			}
			return nil, errors.New("rsa_ek_certificate_enumeration")
		}
		if cur == nil {
			break
		}
		if cur.Length == 0 || cur.Length > 16<<10 || cur.EncodedCert == nil {
			continue
		}
		der := bytes.Clone(unsafe.Slice(cur.EncodedCert, cur.Length))
		cert, err := x509.ParseCertificate(der)
		if err != nil || cert.IsCA {
			continue
		}
		if pub, ok := cert.PublicKey.(*rsa.PublicKey); ok && pub.N.BitLen() == 2048 && pub.E == 65537 {
			return cert, nil
		}
	}
	return nil, errors.New("rsa_ek_certificate_missing")
}

func decodeBinding(data []byte) (ekservice.AKParameters, error) {
	var params ekservice.AKParameters
	r := bytes.NewReader(data)
	for _, dst := range []*[]byte{&params.Public, &params.CreateData, &params.CreateAttestation} {
		var length uint16
		if binary.Read(r, binary.BigEndian, &length) != nil || length == 0 || int(length) > r.Len() {
			return params, errors.New("invalid_pcp_id_binding")
		}
		*dst = make([]byte, length)
		if _, err := io.ReadFull(r, *dst); err != nil {
			return params, errors.New("invalid_pcp_id_binding")
		}
	}
	if r.Len() < 8 {
		return params, errors.New("invalid_pcp_id_binding_signature")
	}
	params.CreateSignature = data[len(data)-r.Len():]
	return params, nil
}

func strictAK(params ekservice.AKParameters) error {
	pub, err := tpm2.DecodePublic(params.Public)
	if err != nil || pub.Type != tpm2.AlgRSA || pub.NameAlg != tpm2.AlgSHA256 || pub.RSAParameters == nil ||
		pub.RSAParameters.KeyBits != 2048 || pub.RSAParameters.Sign == nil ||
		pub.RSAParameters.Sign.Alg != tpm2.AlgRSASSA || pub.RSAParameters.Sign.Hash != tpm2.AlgSHA256 {
		return errors.New("unsupported_ak_algorithm")
	}
	verifier := attest.ActivationParameters{AK: toAttestation(params)}
	if err := verifier.CheckAKParameters(); err != nil {
		return errors.New("invalid_ak_creation_attestation")
	}
	return nil
}

func toAttestation(params ekservice.AKParameters) attest.AttestationParameters {
	return attest.AttestationParameters{Public: params.Public, CreateData: params.CreateData, CreateAttestation: params.CreateAttestation, CreateSignature: params.CreateSignature}
}

func openPCP() (_ *pcpSession, err error) {
	d := new(pcpSession)
	defer func() {
		if err != nil {
			d.close()
		}
	}()
	if openProvider.Find() != nil {
		return nil, errors.New("pcp_missing")
	}
	code, _, _ := openProvider.Call(uintptr(unsafe.Pointer(&d.provider)),
		uintptr(unsafe.Pointer(wide("Microsoft Platform Crypto Provider"))), 0)
	if code != 0 {
		return nil, stageErr("pcp_open", code)
	}
	d.cert, err = rsaEKCert(d.provider)
	if err != nil {
		return nil, err
	}
	// NULL key name is the documented ephemeral CNG creation mode. Do not
	// turn this into a named key: even closing that handle would persist it.
	code, _, _ = createKey.Call(d.provider, uintptr(unsafe.Pointer(&d.key)), uintptr(unsafe.Pointer(wide("RSA"))), 0, 0, 0)
	if code != 0 {
		return nil, stageErr("ephemeral_ak_create", code)
	}
	if err = setDWORD(d.key, "Length", 2048); err != nil {
		return nil, err
	}
	if err = setDWORD(d.key, "PCP_KEY_USAGE_POLICY", 8); err != nil {
		return nil, err
	} // NCRYPT_PCP_IDENTITY_KEY
	if err = setDWORD(d.key, "PCP_RSA_SCHEME_HASH_ALG", uint32(tpm2.AlgSHA256)); err != nil {
		return nil, err
	}
	code, _, _ = finalizeKey.Call(d.key, silent)
	if code != 0 {
		return nil, stageErr("ephemeral_ak_finalize", code)
	}
	binding, err := property(d.key, "PCP_TPM12_IDBINDING")
	if err != nil {
		return nil, err
	}
	d.params, err = decodeBinding(binding)
	if err != nil {
		return nil, err
	}
	if err = strictAK(d.params); err != nil {
		return nil, err
	}
	return d, nil
}

func openDevice() (deviceSession, error) {
	d, err := openPCP()
	if err != nil {
		return nil, err
	}
	if err = d.selfCheck(); err != nil {
		d.close()
		return nil, err
	}
	return d, nil
}

func (d *pcpSession) activate(credential, secret []byte) ([]byte, error) {
	if !tpm2b(credential) || !tpm2b(secret) {
		return nil, rejected
	}
	blob := append(bytes.Clone(credential), secret...)
	name := wide("PCP_TPM12_IDACTIVATION")
	code, _, _ := setProperty.Call(d.key, uintptr(unsafe.Pointer(name)), uintptr(unsafe.Pointer(&blob[0])), uintptr(len(blob)), 0)
	if code != 0 {
		return nil, stageErr("pcp_activate", code)
	}
	// This is an activation operation, not an ordinary blob property. Read the
	// recovered credential in one call, as in Microsoft's PCPTool sample.
	var got [512]byte
	var size uint32
	code, _, _ = getProperty.Call(d.key, uintptr(unsafe.Pointer(name)), uintptr(unsafe.Pointer(&got[0])), uintptr(len(got)), uintptr(unsafe.Pointer(&size)), 0)
	if code != 0 {
		return nil, stageErr("pcp_activation_read", code)
	}
	if size != 32 {
		return nil, errors.New("invalid_activation_size")
	}
	return got[:size], nil
}

func localProbe() string {
	d, err := openDevice()
	if err != nil {
		return err.Error()
	}
	d.close()
	return ""
}

func (d *pcpSession) selfCheck() error {
	// Locally generate a challenge to check the AK and the certificate refer
	// to the same physical key. Manufacturer-root trust is evaluated remotely.
	p := attest.ActivationParameters{EK: d.cert.PublicKey, AK: toAttestation(d.params)}
	want, encrypted, err := p.Generate()
	if err != nil {
		return errors.New("local_makecredential")
	}
	defer clear(want)
	got, err := d.activate(encrypted.Credential, encrypted.Secret)
	if err != nil {
		return err
	}
	defer clear(got)
	if subtle.ConstantTimeCompare(want, got) != 1 {
		return errors.New("local_activation_mismatch")
	}
	return nil
}
