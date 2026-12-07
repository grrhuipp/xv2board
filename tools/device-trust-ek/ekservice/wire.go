package ekservice

// []byte fields use standard padded base64 in JSON. TPM structures in AK are
// inner TPMT_PUBLIC, TPMS_CREATION_DATA, TPMS_ATTEST and TPMT_SIGNATURE.
type AKParameters struct {
	Public            []byte `json:"public"`
	CreateData        []byte `json:"create_data"`
	CreateAttestation []byte `json:"create_attestation"`
	CreateSignature   []byte `json:"create_signature"`
}
type StartRequest struct {
	Message       string       `json:"message"`
	EKCert        []byte       `json:"ek_cert"`
	Intermediates [][]byte     `json:"intermediates,omitempty"`
	AK            AKParameters `json:"ak"`
}
type StartResponse struct {
	Ticket     string `json:"ticket"`
	Credential []byte `json:"credential"`
	Secret     []byte `json:"secret"`
}
type FinishRequest struct {
	Ticket     string `json:"ticket"`
	Activation []byte `json:"activation"`
}
type FinishResponse struct {
	Subject           string `json:"subject"`
	AttestorSignature string `json:"attestor_signature"`
}

const (
	StartPath  = "/v1/windows-tpm-ek/start"
	FinishPath = "/v1/windows-tpm-ek/finish"
	Provider   = "windows_tpm_ek_v1"
)
