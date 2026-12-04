package updater

import (
	"context"
	"crypto/sha256"
	"encoding/hex"
	"fmt"
	"io"
	"net/http"
	"os"
	"os/exec"
	"path/filepath"
	"strings"
	"time"
)

// CurrentExeSHA256 computes the lowercase hex SHA-256 of the running executable.
func CurrentExeSHA256() string {
	exe, err := os.Executable()
	if err != nil {
		return ""
	}
	return FileSHA256(exe)
}

// FileSHA256 computes the lowercase hex SHA-256 of the given file path.
func FileSHA256(path string) string {
	f, err := os.Open(path)
	if err != nil {
		return ""
	}
	defer f.Close()

	h := sha256.New()
	if _, err := io.Copy(h, f); err != nil {
		return ""
	}
	return hex.EncodeToString(h.Sum(nil))
}

// CleanupOldBinary removes any leftover <exe>.old from a previous self-update.
func CleanupOldBinary() {
	exe, err := os.Executable()
	if err != nil {
		return
	}
	_ = os.Remove(exe + ".old")
	_ = os.Remove(exe + ".new")
}

// DownloadAndApply downloads the updated binary from downloadURL, verifies its SHA-256,
// atomically swaps it into place (renaming the running exe to .old on Windows), and
// spawns the new process with the current arguments.
func DownloadAndApply(ctx context.Context, downloadURL, bearerToken, expectedSHA256 string) error {
	exe, err := os.Executable()
	if err != nil {
		return fmt.Errorf("resolve executable: %w", err)
	}
	return downloadAndApplyToPath(ctx, exe, downloadURL, bearerToken, expectedSHA256, true)
}

func downloadAndApplyToPath(ctx context.Context, targetExe, downloadURL, bearerToken, expectedSHA256 string, relaunch bool) error {
	dlCtx, cancel := context.WithTimeout(ctx, 60*time.Second)
	defer cancel()

	req, err := http.NewRequestWithContext(dlCtx, http.MethodGet, downloadURL, nil)
	if err != nil {
		return err
	}
	if bearerToken != "" {
		req.Header.Set("Authorization", "Bearer "+bearerToken)
	}

	resp, err := http.DefaultClient.Do(req)
	if err != nil {
		return fmt.Errorf("download update: %w", err)
	}
	defer resp.Body.Close()

	if resp.StatusCode < 200 || resp.StatusCode >= 300 {
		return fmt.Errorf("update HTTP %d", resp.StatusCode)
	}

	tmpPath := targetExe + ".new"
	out, err := os.OpenFile(tmpPath, os.O_CREATE|os.O_WRONLY|os.O_TRUNC, 0o755)
	if err != nil {
		return fmt.Errorf("create temp update file: %w", err)
	}

	h := sha256.New()
	written, copyErr := io.Copy(io.MultiWriter(out, h), io.LimitReader(resp.Body, 128*1024*1024))
	closeErr := out.Close()
	if copyErr != nil {
		_ = os.Remove(tmpPath)
		return fmt.Errorf("write update: %w", copyErr)
	}
	if closeErr != nil {
		_ = os.Remove(tmpPath)
		return closeErr
	}
	if written < 1024 {
		_ = os.Remove(tmpPath)
		return fmt.Errorf("downloaded update too small (%d bytes)", written)
	}

	gotSHA := hex.EncodeToString(h.Sum(nil))
	if expectedSHA256 != "" && !strings.EqualFold(gotSHA, strings.TrimSpace(expectedSHA256)) {
		_ = os.Remove(tmpPath)
		return fmt.Errorf("sha256 mismatch: got %s want %s", gotSHA, expectedSHA256)
	}

	oldPath := targetExe + ".old"
	_ = os.Remove(oldPath)
	if err := os.Rename(targetExe, oldPath); err != nil {
		_ = os.Remove(tmpPath)
		return fmt.Errorf("backup running exe: %w", err)
	}
	if err := os.Rename(tmpPath, targetExe); err != nil {
		_ = os.Rename(oldPath, targetExe)
		return fmt.Errorf("install new exe: %w", err)
	}

	if relaunch {
		cmd := exec.Command(targetExe, os.Args[1:]...)
		cmd.Dir = filepath.Dir(targetExe)
		if err := cmd.Start(); err != nil {
			return fmt.Errorf("relaunch updated exe: %w", err)
		}
	}

	return nil
}
