package collector

import (
	"context"
	"errors"
	"fmt"
	"math"
	"net"
	"strconv"
	"strings"
	"time"

	"github.com/gosnmp/gosnmp"
)

type hsgqONU struct {
	index  int
	serial *string
	status string
	raw    *string
	reason *string
	rxONU  *float64
	txONU  *float64
	rxOLT  *float64
}

func readHSGQ(ctx context.Context, cfg Config) ([]OLTSample, error) {
	if cfg.HSGQAddress == "" || cfg.HSGQCommunity == "" || cfg.HSGQOIDStatus == "" || cfg.HSGQOIDSerial == "" {
		return nil, errors.New("HSGQ address, community, status OID, and serial OID are required")
	}
	if net.ParseIP(strings.Trim(cfg.HSGQAddress, "[]")) == nil {
		return nil, errors.New("HSGQ_ADDR must be an IP address")
	}
	version := gosnmp.Version2c
	if cfg.HSGQVersion == "1" {
		version = gosnmp.Version1
	}
	client := &gosnmp.GoSNMP{}
	client.Target = strings.Trim(cfg.HSGQAddress, "[]")
	client.Port = cfg.HSGQPort
	client.Community = cfg.HSGQCommunity
	client.Version = version
	client.Timeout = 4 * time.Second
	client.Retries = 1
	client.MaxOids = gosnmp.MaxOids
	client.Context = ctx
	if err := client.Connect(); err != nil {
		return nil, err
	}
	defer client.Conn.Close()

	statuses, err := hsgqWalk(client, cfg.HSGQOIDStatus)
	if err != nil {
		return nil, fmt.Errorf("HSGQ status OID walk failed: %w", err)
	}
	serials, err := hsgqWalk(client, cfg.HSGQOIDSerial)
	if err != nil {
		return nil, fmt.Errorf("HSGQ serial OID walk failed: %w", err)
	}
	reasons := map[int]string{}
	optional := []struct {
		oid string
		dst map[int]string
	}{{cfg.HSGQOIDReason, reasons}}
	optics := []struct {
		oid string
		dst map[int]string
	}{{cfg.HSGQOIDRX, map[int]string{}}, {cfg.HSGQOIDTX, map[int]string{}}, {cfg.HSGQOIDRXOLT, map[int]string{}}}
	for _, item := range optional {
		if item.oid != "" {
			values, walkErr := hsgqWalk(client, item.oid)
			if walkErr != nil {
				return nil, fmt.Errorf("HSGQ optional OID walk failed: %w", walkErr)
			}
			for index, value := range values {
				item.dst[index] = value
			}
		}
	}
	for i := range optics {
		if optics[i].oid == "" {
			continue
		}
		values, walkErr := hsgqWalk(client, optics[i].oid)
		if walkErr != nil {
			return nil, fmt.Errorf("HSGQ optical OID walk failed: %w", walkErr)
		}
		for index, value := range values {
			optics[i].dst[index] = value
		}
	}
	onus := map[int]*hsgqONU{}
	for index, raw := range statuses {
		if index < 16777472 || index > 16777728 {
			continue
		}
		onu := hsgqONUIndex(index)
		item := &hsgqONU{index: onu, status: "unknown"}
		raw = strings.TrimSpace(raw)
		item.raw = stringPointer(raw)
		switch strings.ToLower(raw) {
		case "1", "online", "working", "up":
			item.status = "online"
		case "0", "offline", "down":
			item.status = "offline"
		}
		if serial := strings.TrimSpace(serials[index]); serial != "" && serial != "-" {
			item.serial = stringPointer(strings.ToUpper(serial))
		}
		if reason := strings.TrimSpace(reasons[index]); reason != "" {
			item.reason = &reason
		}
		item.rxONU = scaledOptical(optics[0].dst[index], cfg.HSGQOpticsScale, -45, 10)
		item.txONU = scaledOptical(optics[1].dst[index], cfg.HSGQOpticsScale, -10, 10)
		item.rxOLT = scaledOptical(optics[2].dst[index], cfg.HSGQOpticsScale, -45, 10)
		if item.status != "online" {
			item.rxONU = nil
			item.txONU = nil
			item.rxOLT = nil
		}
		onus[onu] = item
	}
	now := time.Now().UTC()
	out := make([]OLTSample, 0, len(onus))
	for _, item := range onus {
		out = append(out, OLTSample{At: now, OLTID: cfg.HSGQID, Vendor: "HSGQ", PON: cfg.HSGQPON, ONU: item.index,
			Serial: item.serial, Status: item.status, RawStatus: item.raw, RXONU: item.rxONU, TXONU: item.txONU,
			RXOLT: item.rxOLT, Reason: item.reason, Quality: "ok"})
		if item.status == "online" && (item.rxONU != nil || item.txONU != nil || item.rxOLT != nil) {
			out[len(out)-1].OpticalAt = &now
		}
	}
	return out, nil
}

func hsgqWalk(client *gosnmp.GoSNMP, oid string) (map[int]string, error) {
	out := map[int]string{}
	oid = strings.TrimPrefix(strings.TrimSpace(oid), ".")
	err := client.Walk(oid, func(pdu gosnmp.SnmpPDU) error {
		index, err := hsgqIndexFromOID(strings.TrimPrefix(strings.TrimPrefix(pdu.Name, "."), oid+"."))
		if err != nil {
			return err
		}
		out[index] = snmpText(pdu.Value)
		return nil
	})
	return out, err
}

func hsgqIndexFromOID(name string) (int, error) {
	name = strings.TrimPrefix(name, ".")
	parts := strings.Split(name, ".")
	if len(parts) == 3 && (parts[1] != "0" || parts[2] != "0") {
		return 0, nil
	}
	if len(parts) != 1 && len(parts) != 3 {
		return 0, errors.New("unexpected HSGQ index shape")
	}
	index, err := strconv.Atoi(parts[0])
	if err != nil {
		return 0, fmt.Errorf("unexpected HSGQ OID index")
	}
	return index, nil
}

func hsgqONUIndex(index int) int {
	if index >= 16777472 && index <= 16777728 {
		return index - 16777472
	}
	return index
}

func snmpText(value any) string {
	switch x := value.(type) {
	case []byte:
		return strings.TrimSpace(strings.TrimRight(string(x), "\x00"))
	case string:
		return strings.TrimSpace(x)
	default:
		return fmt.Sprint(x)
	}
}

func scaledOptical(raw string, scale, min, max float64) *float64 {
	raw = strings.TrimSpace(raw)
	if raw == "" || scale <= 0 {
		return nil
	}
	value, err := strconv.ParseFloat(raw, 64)
	if err != nil {
		return nil
	}
	value *= scale
	if math.IsNaN(value) || math.IsInf(value, 0) || value < min || value > max || value == 0 {
		return nil
	}
	return &value
}
