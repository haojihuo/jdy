echo "### host $(hostname) mem"; free -g | sed -n 2p; nproc
ls -d /opt/jdy2/*/ 2>/dev/null | tr '\n' ' '; echo
echo "### ai env keys"; grep -oE '^[A-Z0-9_]+=' /opt/jdy2/ai-service/.env 2>/dev/null | tr -d '=' | grep -E 'AI_|DOCGEN|ATOMIC|POINTS|PLAN|CUBE|GATEWAY|GUIDE|OUTLINE|BILLING' | sort | tr '\n' ' '; echo
echo "### docgen"; ls /opt/jdy2/docgen-service 2>/dev/null | head -3; ls /opt/jdy2/src 2>/dev/null | tr '\n' ' '; echo
echo "### vueweb"; ls /opt/jdy2/vueweb 2>/dev/null | tr '\n' ' '; echo; ls /opt/jdy2/vueweb/dist/assets 2>/dev/null | grep -E '^index-.*\.js$'; grep -oE 'index-[A-Za-z0-9_-]+\.js' /opt/jdy2/vueweb/dist/index.html 2>/dev/null
echo "### nginx docgen"; grep -rhoE 'proxy_pass[^;]*92[0-9][0-9]' /etc/nginx 2>/dev/null | sort -u | head; ss -ltnp 2>/dev/null | grep -E ':92[0-9][0-9]' | awk '{print $4}' | sort -u | tr '\n' ' '; echo
echo "### workers"; systemctl list-units --type=service --no-legend 2>/dev/null | grep -iE 'jdy|queue|supervisor|php' | awk '{print $1}' | tr '\n' ' '; echo
ls /etc/supervisor*/conf.d 2>/dev/null; ls /etc/supervisord.d 2>/dev/null
