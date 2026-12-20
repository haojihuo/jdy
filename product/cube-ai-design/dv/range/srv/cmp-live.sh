#!/usr/bin/env bash
# root 跑，只读：靶场里打好补丁的 newcube、vueweb/src 和开发服线上那两棵树比，应该只差 AI 鼠标的文件
D=/srv/jdy-work/DV; L=/opt/jdy2
echo "== newcube（不含依赖、.env、运行数据）"; diff -rq -x vendor -x node_modules -x storage -x .git -x '.env*' -x cache -x 'database.sqlite' -x public $D/src_in/newcube $L/newcube | sed "s#$D/src_in/##; s#$L/##"
echo "== vueweb/src"; diff -rq $D/vueweb/src $L/vueweb/src | sed "s#$D/##; s#$L/##"
