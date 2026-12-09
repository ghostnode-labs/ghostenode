import subprocess,json,sys,os,numpy as np,re
def dur(p):
    return float(subprocess.check_output(['ffprobe','-v','error','-show_entries','format=duration','-of','csv=p=0',p]).decode().strip())
def decode(p,sr=24000,start=None,length=None):
    cmd=['ffmpeg','-v','error']
    cmd+=['-i',p,'-ac','1','-ar',str(sr),'-f','f32le','-']
    return np.frombuffer(subprocess.check_output(cmd),dtype=np.float32)
def pick(p,W=3.0,maxlen=4.0,manual=None):
    sr=24000
    x=decode(p,sr)
    d=len(x)/sr
    if manual: return manual[0],manual[1],d
    fr=int(0.02*sr); n=len(x)//fr
    r=np.sqrt((x[:n*fr].reshape(n,fr)**2).mean(1)+1e-12); db=20*np.log10(r)
    pk=db.max(); fl=pk-40
    # trim edges
    act=np.where(db>pk-45)[0]
    a=act[0]*0.02; b=(act[-1]+1)*0.02
    if b-a<=maxlen: 
        s=max(0,a-0.03); e=min(d,b+0.03); return s,e-s,d
    w=int(W/0.02); c=np.maximum(db,fl); cs=np.concatenate([[0],np.cumsum(c)])
    sc=(cs[w:]-cs[:-w])/w
    # restrict to active region
    i=int(np.argmax(sc)); return i*0.02,W,d
def render(src,slug,start,length,outdir,gain=0.0):
    base=['ffmpeg','-v','error','-y','-ss',f'{start:.3f}','-t',f'{length:.3f}','-i',src,'-ac','1','-ar','48000']
    # pass1 measure
    m=subprocess.run(['ffmpeg','-v','info','-nostats']+base[3:]+['-af','loudnorm=I=-16:TP=-1.5:LRA=11:print_format=json','-f','null','-'],capture_output=True,text=True)
    j=json.loads(re.search(r'\{[^{}]*"input_i"[^{}]*\}',m.stderr,re.S).group(0))
    fo=max(length-0.02,0)
    ln=f"loudnorm=I=-16:TP=-1.5:LRA=11:measured_I={j['input_i']}:measured_TP={j['input_tp']}:measured_LRA={j['input_lra']}:measured_thresh={j['input_thresh']}:offset={j['target_offset']}:linear=true"
    g=(f"volume={gain:.2f}dB,alimiter=limit=0.89," if gain else "")
    af=f"{ln},{g}aresample=48000,afade=t=in:st=0:d=0.02,afade=t=out:st={fo:.3f}:d=0.02"
    o1=os.path.join(outdir,slug+'.opus');o2=os.path.join(outdir,slug+'.mp3')
    subprocess.check_call(base+['-af',af,'-c:a','libopus','-b:a','48k','-application','audio',o1])
    subprocess.check_call(base+['-af',af,'-c:a','libmp3lame','-b:a','96k',o2])
    return o1,o2
def lufs(p):
    m=subprocess.run(['ffmpeg','-hide_banner','-i',p,'-af','ebur128=peak=true','-f','null','-'],capture_output=True,text=True)
    mm=re.findall(r'I:\s+(-?[\d.]+) LUFS',m.stderr); return float(mm[-1]) if mm else None
