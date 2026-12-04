package updater

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"net/http"
	"net/http/httptest"
	"os"
	"path/filepath"
	"testing"
)

func TestDownloadAndApplyToPathVerifiesSHA256AndSwaps(t *testing.T) {
	dir := t.TempDir()
	target := filepath.Join(dir, "pacefriend-client.exe")
	if err := os.WriteFile(target, []byte("old-binary-content"), 0o755); err != nil {
		t.Fatal(err)
	}

	newPayload := make([]byte, 4096)
	copy(newPayload, []byte("new-pacefriend-binary-v1.3.0"))
	sum := sha256.Sum256(newPayload)
	expectedSHA := hex.EncodeToString(sum[:])

	srv := httptest.NewServer(http.HandlerFunc(func(w http.ResponseWriter, r *http.Request) {
		if r.Header.Get("Authorization") != "Bearer tok-123" {
			http.Error(w, "unauthorized", http.StatusUnauthorized)
			return
		}
		_, _ = w.Write(newPayload)
	}))
	defer srv.Close()

	// Bad SHA256 must fail and leave original binary untouched
	if err := downloadAndApplyToPath(context.Background(), target, srv.URL, "tok-123", "deadbeef", false); err == nil {
		t.Fatal("expected sha256 mismatch error")
	}
	gotOld, _ := os.ReadFile(target)
	if string(gotOld) != "old-binary-content" {
		t.Fatalf("original binary was modified on sha mismatch")
	}

	// Valid SHA256 must swap atomically
	if err := downloadAndApplyToPath(context.Background(), target, srv.URL, "tok-123", expectedSHA, false); err != nil {
		t.Fatalf("unexpected update error: %v", err)
	}
	if FileSHA256(target) != expectedSHA {
		t.Fatalf("installed binary sha256 mismatch")
	}
	if _, err := os.Stat(target + ".old"); err != nil {
		t.Fatalf("expected .old backup binary to exist: %v", err)
	}
}
