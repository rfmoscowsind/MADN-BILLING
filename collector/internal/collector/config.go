package collector

import (
	"errors"
	"fmt"
	"net"
	"net/url"
	"os"
	"strconv"
	"strings"
	"time"
)

type Config struct {
	DSN string

	RouterAddress string
	RouterUser    string
	RouterPass    string

	ACSURL                  string
	ACSUser                 string
	ACSPass                 string
	ACSAllowUnauthenticated bool

	GlobalURL        string
	GlobalUser       string
	GlobalPass       string
	GlobalPONs       string
	GlobalTLSVerify  bool
	GlobalCertSHA256 string

	HSGQID          string
	HSGQAddress     string
	HSGQPort        uint16
	HSGQVersion     string
	HSGQCommunity   string
	HSGQOIDStatus   string
	HSGQOIDSerial   string
	HSGQOIDReason   string
	HSGQOIDRX       string
	HSGQOIDTX       string
	HSGQOIDRXOLT    string
	HSGQPON         int
	HSGQOpticsScale float64

	HTTPTimeout time.Duration
}

func LoadConfig() (Config, error) {
	get := func(k string) string { return strings.TrimSpace(os.Getenv(k)) }
	c := Config{
		DSN:                     get("TELEMETRY_DSN"),
		RouterAddress:           get("ROUTEROS_ADDR"),
		RouterUser:              get("ROUTEROS_USER"),
		RouterPass:              os.Getenv("ROUTEROS_PASS"),
		ACSURL:                  strings.TrimRight(get("ACS_URL"), "/"),
		ACSUser:                 get("ACS_USER"),
		ACSPass:                 os.Getenv("ACS_PASS"),
		ACSAllowUnauthenticated: envBool("ACS_ALLOW_UNAUTHENTICATED", false),
		GlobalURL:               strings.TrimRight(get("GLOBAL_OLT_URL"), "/"),
		GlobalUser:              get("GLOBAL_OLT_USER"),
		GlobalPass:              os.Getenv("GLOBAL_OLT_PASS"),
		GlobalPONs:              get("GLOBAL_OLT_PONS"),
		GlobalTLSVerify:         envBool("GLOBAL_OLT_TLS_VERIFY", true),
		GlobalCertSHA256:        strings.ToLower(get("GLOBAL_CERT_SHA256")),
		HSGQID:                  get("HSGQ_OLT_ID"),
		HSGQAddress:             get("HSGQ_ADDR"),
		HSGQVersion:             strings.ToLower(get("HSGQ_VERSION")),
		HSGQCommunity:           os.Getenv("HSGQ_COMMUNITY"),
		HSGQOIDStatus:           get("HSGQ_OID_STATUS"),
		HSGQOIDSerial:           get("HSGQ_OID_SERIAL"),
		HSGQOIDReason:           get("HSGQ_OID_REASON"),
		HSGQOIDRX:               get("HSGQ_OID_RX"),
		HSGQOIDTX:               get("HSGQ_OID_TX"),
		HSGQOIDRXOLT:            get("HSGQ_OID_RX_OLT"),
		HTTPTimeout:             12 * time.Second,
		HSGQOpticsScale:         1,
	}
	port := get("HSGQ_PORT")
	if port == "" {
		c.HSGQPort = 161
	} else {
		v, err := strconv.ParseUint(port, 10, 16)
		if err != nil || v == 0 {
			return c, errors.New("HSGQ_PORT must be between 1 and 65535")
		}
		c.HSGQPort = uint16(v)
	}
	pon := get("HSGQ_PON")
	if pon == "" {
		c.HSGQPON = 1
	} else {
		v, err := strconv.Atoi(pon)
		if err != nil || v < 1 || v > 256 {
			return c, errors.New("HSGQ_PON must be between 1 and 256")
		}
		c.HSGQPON = v
	}
	if c.HSGQID == "" {
		c.HSGQID = "hsgq"
	}
	if c.GlobalPONs == "" {
		c.GlobalPONs = "1"
	}
	if c.DSN == "" {
		return c, errors.New("TELEMETRY_DSN is required")
	}
	if c.RouterAddress != "" && (c.RouterUser == "" || c.RouterPass == "") {
		return c, errors.New("ROUTEROS_USER and ROUTEROS_PASS are required when ROUTEROS_ADDR is set")
	}
	if (c.ACSUser == "") != (c.ACSPass == "") {
		return c, errors.New("ACS_USER and ACS_PASS must be provided together")
	}
	if c.ACSURL != "" && c.ACSUser == "" {
		u, err := url.Parse(c.ACSURL)
		if err != nil || !c.ACSAllowUnauthenticated || (u.Scheme != "http" && u.Scheme != "https") || u.User != nil || !net.ParseIP(u.Hostname()).IsPrivate() {
			return c, errors.New("ACS credentials required; unauthenticated private NBI requires explicit ACS_ALLOW_UNAUTHENTICATED")
		}
	}
	if c.GlobalURL != "" && (c.GlobalUser == "" || c.GlobalPass == "") {
		return c, errors.New("GLOBAL_OLT_USER and GLOBAL_OLT_PASS are required when GLOBAL_OLT_URL is set")
	}
	if c.HSGQAddress != "" && (c.HSGQCommunity == "" || c.HSGQOIDStatus == "" || c.HSGQOIDSerial == "") {
		return c, errors.New("HSGQ community, status OID, and serial OID are required when HSGQ_ADDR is set")
	}
	if c.HSGQVersion == "" {
		c.HSGQVersion = "2c"
	}
	if c.HSGQVersion != "1" && c.HSGQVersion != "2c" {
		return c, fmt.Errorf("unsupported HSGQ SNMP version %q; use 1 or 2c", c.HSGQVersion)
	}
	scale := get("HSGQ_OPTICS_SCALE")
	if scale != "" {
		v, err := strconv.ParseFloat(scale, 64)
		if err != nil || v <= 0 || v > 1000 {
			return c, errors.New("HSGQ_OPTICS_SCALE must be greater than 0 and at most 1000")
		}
		c.HSGQOpticsScale = v
	}
	return c, nil
}

func envBool(key string, fallback bool) bool {
	v := strings.ToLower(strings.TrimSpace(os.Getenv(key)))
	if v == "" {
		return fallback
	}
	return v == "1" || v == "true" || v == "yes"
}
