# Which server run.ps1 / push.ps1 / push-dir.ps1 talk to. Dot-sourced by them; sets $h, $sshOpts, $scpOpts.
#   default            -> dev server 64.83.33.218 (cloud.ddjfb-jdy.com), where all changes go since 2026-12-05
#   $env:JDY2_TARGET = 'old' -> the old test server 114.66.45.215 (jdy-cloud.jdyclouds.com, 5174)
# The dev server is only reachable from this PC when the connection leaves through the WLAN adapter
# (through the local proxy the SSH banner never arrives), so its options bind the source address.
# $env:JDY2_BIND_IP overrides that address if the WLAN address changes. Host keys of the dev server
# are kept in D:\cursor\jdy-dev_known_hosts (nothing is written to the C: drive).
$target = if ($env:JDY2_TARGET) { $env:JDY2_TARGET } else { 'dev' }
switch ($target) {
  'dev' {
    $h = 'root@64.83.33.218'
    $bind = if ($env:JDY2_BIND_IP) { $env:JDY2_BIND_IP } else { '192.168.18.11' }
    $common = @('-o', 'BatchMode=yes', '-o', 'ConnectTimeout=20', '-o', 'UserKnownHostsFile=D:\cursor\jdy-dev_known_hosts', '-o', 'StrictHostKeyChecking=yes')
    $sshOpts = @('-b', $bind, '-o', 'ServerAliveInterval=15') + $common
    $scpOpts = @('-o', "BindAddress=$bind") + $common
  }
  'old' {
    $h = 'root@114.66.45.215'
    $sshOpts = @('-o', 'ConnectTimeout=20', '-o', 'ServerAliveInterval=15')
    $scpOpts = @('-o', 'ConnectTimeout=20')
  }
  default { throw "JDY2_TARGET must be 'dev' or 'old', got: $target" }
}
