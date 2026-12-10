import { clientAppUrl, menuUrl } from './clientMenuUrl'
import { detectLocale, qrPageMessages } from './qrPageLocale'

declare class LocalQRCode {
  constructor(type: number, errorCorrectionLevel: number)
  addData(data: string): void
  make(): void
  getModuleCount(): number
  isDark(row: number, column: number): boolean
}
declare const LocalQRError: { M: number }

const form = document.querySelector('form')!
const address = document.querySelector<HTMLInputElement>('#base')!
const canvas = document.querySelector<HTMLCanvasElement>('#canvas')!
const link = document.querySelector<HTMLParagraphElement>('#link')!
const print = document.querySelector<HTMLButtonElement>('#print')!
const tableToken = new URLSearchParams(location.search).get('t')
const locale = detectLocale()
const copy = qrPageMessages[locale]

document.documentElement.lang = locale
document.documentElement.dir = locale === 'ar' ? 'rtl' : 'ltr'
document.title = copy.pageTitle
document.querySelector<HTMLHeadingElement>('#heading')!.textContent = copy.heading
document.querySelector<HTMLSpanElement>('#address-label')!.textContent = copy.menuAddress
document.querySelector<HTMLButtonElement>('#generate')!.textContent = copy.generate
print.textContent = copy.print
link.dir = 'ltr'

function render(event?: SubmitEvent) {
  event?.preventDefault()
  canvas.hidden = true
  print.disabled = true
  link.textContent = ''
  if (!tableToken || !/^[A-Za-z0-9]{48}$/.test(tableToken)) {
    link.textContent = copy.invalidTable
    return
  }

  let url: URL
  try {
    url = menuUrl(address.value, tableToken)
  } catch {
    link.textContent = copy.invalidAddress
    return
  }

  try {
    const qr = new LocalQRCode(-1, LocalQRError.M)
    qr.addData(url.href)
    qr.make()

    const size = qr.getModuleCount()
    const scale = 5
    const margin = 4
    const context = canvas.getContext('2d')
    if (!context) {
      link.textContent = copy.drawFailure
      return
    }
    canvas.width = canvas.height = (size + margin * 2) * scale
    context.fillStyle = 'white'
    context.fillRect(0, 0, canvas.width, canvas.height)
    context.fillStyle = 'black'
    for (let row = 0; row < size; row++) {
      for (let column = 0; column < size; column++) {
        if (qr.isDark(row, column)) context.fillRect((column + margin) * scale, (row + margin) * scale, scale, scale)
      }
    }

    link.textContent = url.href
    canvas.hidden = false
    print.disabled = false
  } catch {
    link.textContent = copy.generateFailure
  }
}

address.value = clientAppUrl
form.addEventListener('submit', render)
print.addEventListener('click', () => window.print())
render()
