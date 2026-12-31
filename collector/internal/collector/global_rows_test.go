package collector

import "testing"

func TestGlobalMissingRowEnd(t *testing.T) {
	rows := parseGlobalRows([]byte("<tr><td>GPON0/1:17</td><td>N/A</td><td>NULL</td><td>NULL</td><td>NULL</td><TR class='onu'><td>GPON0/1:18</td><td>N/A</td><td>-7.04</td><td>2.55</td><td>0.00</td></tr>"))
	if len(rows) != 2 || len(rows[0]) != 5 || len(rows[1]) != 5 || rows[0][2] != "NULL" || rows[1][0] != "GPON0/1:18" || rows[1][2] != "-7.04" {
		t.Fatalf("ONU row boundaries lost: %v", rows)
	}
}
