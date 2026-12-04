package version

// Version holds the semantic version of the PaceFriend client.
// Overridden at build time via -ldflags "-X github.com/pacefriend/client/internal/version.Version=...".
var Version = "1.3.0"
