#!/bin/sh
set -e
ip=${1:-$(hostname -i)}
rm -f /tmp/nodes-*.conf
for port in 7000 7001 7002; do
    redis-server --port "$port" --cluster-enabled yes --cluster-config-file "/tmp/nodes-$port.conf" --protected-mode no --save '' --appendonly no --daemonize yes
done
sleep 1
redis-cli --cluster create "$ip:7000" "$ip:7001" "$ip:7002" --cluster-replicas 0 --cluster-yes
exec tail -f /dev/null
