#!/bin/bash
# trap ctrl-c and call ctrl_c()
trap ctrl_c INT
trap ctrl_c TERM
function ctrl_c() {
   echo "CTRL-C pressed, killing ardop"
   killall ardopcf
   exit 0
}

source ~/localize.env

/home/pi/digibanner.py -b "ARDOP" -s "//digipi:8515 " -t http://digipi:8514 -d $NEWDISPLAYTYPE

#cd /tmp && /usr/local/bin/piardopc  
cd /tmp && /usr/local/bin/ardopcf  8515 plughw:0,0 plughw:0,0
