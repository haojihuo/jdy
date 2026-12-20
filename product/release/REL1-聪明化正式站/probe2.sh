cd /opt/jdy2/docgen-service && find . \( -path ./vendor -o -path ./storage -o -path ./bootstrap/cache -o -path ./tests \) -prune -o -type f ! -name ".env*" ! -name "._*" -print0 | xargs -0 md5sum | sort -k2 > /tmp/.dgmd5.$$; echo "### dgmd5"; cat /tmp/.dgmd5.$$; rm -f /tmp/.dgmd5.$$
echo "### cron"; crontab -l 2>/dev/null | grep -E 'ai-service|queue' | sed -E 's/[A-Za-z0-9]{24,}/<x>/g' | head; ls /etc/cron.d 2>/dev/null | tr '\n' ' '; grep -rhE 'ai-service.*queue' /etc/cron.d 2>/dev/null | head -5
echo "### procs"; ps -eo args | grep -E 'ai-service.*queue:work' | grep -v grep | head -8
