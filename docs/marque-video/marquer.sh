#!/usr/bin/env bash
# Version marquée d'un réel BANGO, pour le téléchargement et le partage hors de l'app.
# Animation « Éclat » (29/11/2026).
#
#   marquer.sh <entrée.mp4> <sortie.mp4> <pseudo sans @> [fr|en]
#
# 1. Pendant la vidéo : le logo BANGO et le @pseudo en haut à gauche, puis en
#    bas à droite à partir de la moitié (fondu de 0,25 s), comme TikTok.
#    Changer de coin empêche de recadrer la marque.
# 2. Les 4 dernières images se brouillent (couleurs décalées, barre rouge),
#    puis coupe nette vers l'écran de fin de 2,5 s, fond noir avec une lueur
#    rouge douce : BANGO arrive en éclat rouge et blanc, puis le @pseudo et
#    « Retrouve-moi sur Bango », en petit. Le son de la vidéo s'arrête avec
#    elle (fondu de 0,3 s) ; l'écran de fin a son propre son s'il est fourni.
#
# Le pseudo passe par un fichier texte (textfile=), jamais dans le filtre :
# aucun caractère du pseudo ne peut casser ou détourner la commande ffmpeg.
# Code de sortie non nul en cas d'échec : la vidéo n'est alors jamais servie.
set -euo pipefail

IN=$1; OUT=$2; HANDLE=${3#@}; LOCALE=${4:-fr}
DIR="$(cd "$(dirname "$0")/assets" && pwd)"
[ -f "$IN" ] || { echo "entrée introuvable : $IN" >&2; exit 2; }
[ -n "$HANDLE" ] || { echo "pseudo vide" >&2; exit 2; }

TMP=$(mktemp -d)
trap 'rm -rf "$TMP"' EXIT
printf '@%s' "$HANDLE" > "$TMP/pseudo.txt"
if [ "$LOCALE" = en ]; then printf 'Find me on Bango' > "$TMP/phrase.txt"; else printf 'Retrouve-moi sur Bango' > "$TMP/phrase.txt"; fi

# Sous Git Bash (Windows, essais locaux), ffmpeg veut des chemins Windows.
if command -v cygpath >/dev/null 2>&1; then DIR=$(cygpath -m "$DIR"); TMP_FF=$(cygpath -m "$TMP"); else TMP_FF=$TMP; fi

IFS=x read -r W H <<<"$(ffprobe -v error -select_streams v:0 -show_entries stream=width,height -of csv=p=0:s=x "$IN" | tr -d '\r')"
D=$(ffprobe -v error -show_entries format=duration -of csv=p=0 "$IN" | tr -d '\r')
HAS_AUDIO=$(ffprobe -v error -select_streams a -show_entries stream=index -of csv=p=0 "$IN" | tr -d '\r' | head -1)
[ -n "$W" ] && [ -n "$H" ] && [ -n "$D" ] || { echo "vidéo illisible : $IN" >&2; exit 2; }
FPS=30; E=2.5

# Tailles et positions, proportionnelles à la largeur (référence 1080 px).
eval "$(awk -v W="$W" -v H="$H" -v D="$D" 'function ev(x) { return int(x / 2 + 0.5) * 2 }
BEGIN {
  pad = int(W * 0.045 + 0.5)
  # Discret (29/11/2026 : « plus fin, moins imposant ») : 17 % de la largeur, texte à 3,2 %.
  ww = ev(W * 0.17); wh = int(ww * 520 / 1320 + 0.5); off = int(ww * 60 / 1320 + 0.5)
  fs = int(W * 0.032 + 0.5); gap = int(W * 0.006 + 0.5)
  letters = int(wh * 450 / 520 + 0.5)          # bas des lettres dans filigrane.png
  x1 = pad - off; y1 = int(H * 0.05 + 0.5)
  x2 = W - ww + off - pad; y2 = H - int(H * 0.14 + 0.5) - letters - gap - fs
  M = D / 2
  G = D - 4 / 30                                # début du brouillage : les 4 dernières images
  # Écran de fin : le gabarit 1080×1920 ramené à la taille de la vidéo.
  k = (W / 1080 < H / 1920) ? W / 1080 : H / 1920
  oy = (H - 1920 * k) / 2
  printf "PAD=%d WW=%d X1=%d Y1=%d X2=%d Y2=%d FS=%d T1=%d T2=%d M=%.3f MF=%.3f G=%.3f ", pad, ww, x1, y1, x2, y2, fs, y1 + letters + gap, y2 + letters + gap, M, M - 0.25, G
  printf "SH=%d BH=%d HFS=%d PFS=%d HY=%.1f PY=%.1f HD=%.1f PD=%.1f AF=%.3f\n", ev(W * 0.013), ev(H * 0.08), int(40 * k + 0.5), int(30 * k + 0.5), oy + 1000 * k, oy + 1058 * k, 16 * k, 12 * k, (D > 0.3) ? D - 0.3 : 0
}')"

FONT_B="$DIR/Manrope_600SemiBold.ttf"; FONT_T="$DIR/Manrope_700Bold.ttf"
# ffmpeg lit les chemins des filtres avec « : » et « \ » comme séparateurs : on les échappe.
esc() { printf '%s' "$1" | sed -e 's/\\/\\\\/g' -e 's/:/\\:/g' -e "s/'/\\\\'/g"; }
FB=$(esc "$FONT_B"); FT=$(esc "$FONT_T"); PT=$(esc "$TMP_FF/pseudo.txt"); PH=$(esc "$TMP_FF/phrase.txt")

TXT="fontcolor=white:shadowcolor=black@0.35:shadowx=0:shadowy=1"
A1="if(lt(t,$M-0.25),0.82,if(lt(t,$M),0.82*($M-t)/0.25,0))"
A2="if(lt(t,$M),0,if(lt(t,$M+0.25),0.82*(t-$M)/0.25,0.82))"
# Brouillage : la barre rouge saute d'une hauteur à l'autre, une position par image.
BARY="if(lt(t,$G+0.034),ih*0.22,if(lt(t,$G+0.067),ih*0.58,if(lt(t,$G+0.1),ih*0.36,ih*0.70)))"
# Écran de fin : le @pseudo de 0,68 à 1,04 s, la phrase de 1,04 à 1,40 s (sortie amortie).
EASE_H="(1-pow(1-clip((t-0.68)/0.36,0,1),3))"
EASE_P="(1-pow(1-clip((t-1.04)/0.36,0,1),3))"

# Le son de l'écran de fin : assets/son-fin.wav s'il existe (validé à l'oreille par
# l'équipe), sinon du silence. SON_FIN=<fichier> le remplace pour les essais.
SON=${SON_FIN:-$DIR/son-fin.wav}
if [ -f "$SON" ]; then
  command -v cygpath >/dev/null 2>&1 && SON=$(cygpath -m "$SON")
  SON_IN=(-i "$SON")
  END_AUDIO="[3:a]aresample=48000,aformat=sample_fmts=fltp:channel_layouts=stereo,apad,atrim=0:$E[a1];"
else
  SON_IN=()
  END_AUDIO="anullsrc=r=48000:cl=stereo,atrim=0:$E,aformat=sample_fmts=fltp:channel_layouts=stereo[a1];"
fi

if [ -n "$HAS_AUDIO" ]; then
  AUDIO="[0:a]aresample=48000,afade=t=out:st=$AF:d=0.3,aformat=sample_fmts=fltp:channel_layouts=stereo[a0];"
else
  AUDIO="anullsrc=r=48000:cl=stereo,atrim=0:$D[a0];"
fi

ffmpeg -v error -y \
  -i "$IN" \
  -loop 1 -framerate $FPS -t "$D" -i "$DIR/filigrane.png" \
  -i "$DIR/fin-gabarit.mp4" \
  ${SON_IN[@]+"${SON_IN[@]}"} \
  -filter_complex "
    [0:v]fps=$FPS,scale=$W:$H,setsar=1,format=yuv420p[v0];
    [1]scale=$WW:-1,format=rgba,colorchannelmixer=aa=0.82,split[wa][wb];
    [wa]fade=t=out:st=$MF:d=0.25:alpha=1[w1];
    [wb]fade=t=in:st=$M:d=0.25:alpha=1[w2];
    [v0][w1]overlay=$X1:$Y1:shortest=1[v1];
    [v1][w2]overlay=$X2:$Y2:shortest=1,
      drawtext=fontfile='$FT':textfile='$PT':fontsize=$FS:$TXT:x=$PAD+2:y=$T1:alpha='$A1',
      drawtext=fontfile='$FT':textfile='$PT':fontsize=$FS:$TXT:x=w-tw-$PAD:y=$T2:alpha='$A2',
      rgbashift=rh=-$SH:bh=$SH:enable='gte(t,$G)',
      eq=saturation=1.8:contrast=1.15:enable='gte(t,$G)',
      drawbox=x=0:y='$BARY':w=iw:h=$BH:color=0xD80F0F:t=fill:enable='gte(t,$G)',
      format=yuv420p[main];
    [2:v]fps=$FPS,scale=$W:$H:force_original_aspect_ratio=decrease,pad=$W:$H:(ow-iw)/2:(oh-ih)/2:color=black,setsar=1,
      drawtext=fontfile='$FB':textfile='$PT':fontsize=$HFS:fontcolor=white@0.92:x=(w-tw)/2:y='$HY+$HD*(1-$EASE_H)':alpha='$EASE_H',
      drawtext=fontfile='$FB':textfile='$PH':fontsize=$PFS:fontcolor=white@0.5:x=(w-tw)/2:y='$PY+$PD*(1-$EASE_P)':alpha='$EASE_P',
      format=yuv420p[end];
    $AUDIO
    $END_AUDIO
    [main][a0][end][a1]concat=n=2:v=1:a=1[v][a]
  " \
  -map "[v]" -map "[a]" -c:v libx264 -preset fast -crf 20 -pix_fmt yuv420p -c:a aac -b:a 128k -movflags +faststart "$OUT"

[ -s "$OUT" ] || { echo "sortie vide" >&2; exit 1; }
echo "$OUT"
