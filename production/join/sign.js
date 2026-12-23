const qr=qrcode(0,'M'),box=document.querySelector('#qr')
qr.addData(box.dataset.url)
qr.make()
box.innerHTML=qr.createImgTag(8,32)
const download=document.createElement('a')
download.href=box.firstChild.src
download.download='shop-signup.gif'
download.textContent='Download QR code'
const image=box.querySelector('img')
Object.assign(image.style,{display:'block',margin:'0 auto',maxWidth:'100%',height:'auto'})
const caption=document.createElement('div')
caption.style.textAlign='center'
caption.append(download)
box.after(caption)
const address=caption.nextElementSibling
if(address?.tagName==='P')Object.assign(address.style,{textAlign:'center',overflowWrap:'anywhere'})
document.querySelector('#print').onclick=()=>window.print()
