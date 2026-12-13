param([Parameter(Mandatory)][string]$Original,[string]$Encoder='ffmpeg',[string]$Output='local-only/film')
$ErrorActionPreference='Stop'
if((Get-FileHash -LiteralPath $Original).Hash -ne '13fb4d6e21cba41ae693597a371dd24d9968e0fdadb3037aa611ff2581fc0bb0'){throw 'Unexpected Bolero source.'}
[IO.Directory]::CreateDirectory($Output) | Out-Null
# Four silent cuts matched to the approved 112-frame edit. End points are exclusive.
$filters='[0:v]split=4[a][b][c][d];[a]trim=start_frame=105:end_frame=132,setpts=PTS-STARTPTS[A];[b]trim=start_frame=137:end_frame=158,setpts=PTS-STARTPTS[B];[c]trim=start_frame=175:end_frame=197,setpts=PTS-STARTPTS[C];[d]trim=start_frame=63:end_frame=105,setpts=PTS-STARTPTS[D];[A][B][C][D]concat=n=4:v=1:a=0,settb=1/17,setpts=N'
foreach($width in 480,720,1080){
 $height=[int]([Math]::Round($width*8/9)*2)
 $target=Join-Path $Output "$width.mp4"
 & $Encoder -loglevel error -nostdin -n -i $Original -filter_complex "$filters,scale=${width}:$height,setsar=1[out]" -map '[out]' -r 17 -an -map_metadata -1 -c:v libx264 -pix_fmt yuv420p -crf 20 -preset medium -threads 3 -movflags +faststart $target
 if($LASTEXITCODE){throw 'Film preparation failed.'}
 Get-FileHash -LiteralPath $target
}
