// Output stays silent. Only the first input can be saved as a source.
class Trial extends AudioWorkletProcessor {
    constructor() {
        super()
        this.size=Math.round(sampleRate*.04)
        this.dry=new Float32Array(this.size)
        this.n=0
        this.energy=0
        this.peak=0
    }
    process([input]) {
        if(input.length!==2) {
            this.port.postMessage({invalid:true})
            return false
        }
        const [direct,room]=input
        for(let i=0;i<direct.length;i++) {
            this.dry[this.n++]=direct[i]
            this.energy+=room[i]*room[i]
            this.peak=Math.max(this.peak,Math.abs(room[i]),Math.abs(direct[i]))
            if(this.n===this.size) {
                const dry=this.dry
                this.port.postMessage({dry,room:Math.sqrt(this.energy/this.n),peak:this.peak,
                    end:(currentFrame+i+1)*1000/sampleRate},[dry.buffer])
                this.n=0
                this.dry=new Float32Array(this.size)
                this.energy=0
                this.peak=0
            }
        }
        return true
    }
}
registerProcessor('vp3-trial',Trial)
